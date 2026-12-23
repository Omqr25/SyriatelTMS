<?php

namespace App\Services\Matching;

use App\Enums\UserRole;
use App\Models\Position;
use App\Models\TrainingProgram;
use App\Services\Audit\SecurityAudit;
use App\Services\MatchingServiceClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MatchingTerminology
{
    public function __construct(
        private MatchingAssessments $assessments,
        private MatchingReviews $reviews,
        private MatchingServiceClient $client,
        private SecurityAudit $audit,
    ) {}

    public static function active(bool $lock = false): array
    {
        $head = DB::table('matching_terminology')->whereNotNull('published_from')
            ->when($lock, fn ($q) => $q->sharedLock())->latest('id')->first();

        return $head ? self::pin($head) : ['registry_version' => 'test-v1'];
    }

    public static function pin(object $change): array
    {
        if (substr(hash('sha256', $change->snapshot), 0, 32) !== $change->revision) {
            throw new AllocationProblem('registry_invalid');
        }

        return ['registry_version' => $change->revision, 'registry_snapshot' => $change->snapshot];
    }

    private function concepts(array $pin): array
    {
        $response = $this->client->registry($pin);
        if (($response['error'] ?? null) === 'alias_collision') {
            throw new AllocationProblem('alias_collision');
        }
        if (($response['registry_version'] ?? null) !== $pin['registry_version']
            || empty($response['concepts']) || ! is_array($response['concepts']) || ! array_is_list($response['concepts'])) {
            throw new AllocationProblem('registry_invalid');
        }

        return $response['concepts'];
    }

    public static function publisher(int $actor): bool
    {
        return in_array((string) $actor, array_map('trim', explode(',', (string) config('services.matching.publishers'))), true);
    }

    private function historical(string $revision): array
    {
        if ($revision === 'test-v1') {
            return ['registry_version' => $revision];
        }
        $saved = DB::table('matching_terminology')->whereNotNull('published_from')->where('revision', $revision)->first();
        if (! $saved) {
            throw new AllocationProblem('registry_invalid');
        }

        return self::pin($saved);
    }

    public function export(int $program, string $revision): array
    {
        $pin = $this->historical($revision);
        $this->audit->access('download', 'matching_terminology', $program, $program);

        return ['version' => $pin['registry_version'], 'concepts' => $this->concepts($pin)];
    }

    public function catalog(TrainingProgram $program, int $actor): array
    {
        $pin = self::active();
        $concepts = $this->concepts($pin);
        $columns = ['id', 'action', 'base', 'revision', 'reason', 'proposed_by', 'approved_by', 'created_at', 'published_at'];
        $published = DB::table('matching_terminology')->whereNotNull('published_from')->latest('id')->get($columns);
        $pending = DB::table('matching_terminology')->where('program_id', $program->id)
            ->where('base', $pin['registry_version'])->whereNull('published_from')->latest('id')->get([...$columns, 'snapshot']);
        foreach ($pending as $proposal) {
            $proposal->concepts = json_decode(self::pin($proposal)['registry_snapshot'], true, flags: JSON_THROW_ON_ERROR)['concepts'];
            unset($proposal->snapshot);
            $proposal->can_publish = self::publisher($actor) && $actor !== $proposal->proposed_by;
        }
        $exceptions = self::exceptions($program->id, $program->positions()->where('enabled', true)->get())->map(fn ($row) => [
            'id' => $row->id, 'position_id' => $row->position_id, 'major' => $row->major, 'reason' => $row->reason,
        ])->values();
        $this->audit->access('view', 'matching_terminology', $program->id, $program->id);

        return ['registry_version' => $pin['registry_version'], 'concepts' => $concepts, 'history' => $published,
            'pending' => $pending, 'exceptions' => $exceptions, 'publisher' => self::publisher($actor)];
    }

    public function propose(int $program, int $actor, array $data): array
    {
        $pin = self::active();
        if ($pin['registry_version'] !== $data['base']) {
            throw new AllocationProblem('review_stale');
        }
        $current = $this->concepts($pin);
        $action = $data['action'];
        $next = $current;
        if ($action === 'restore') {
            $next = $this->concepts($this->historical($data['source']));
        } elseif ($action === 'import') {
            $next = $data['concepts'];
        } else {
            $index = array_search($data['concept'], array_column($current, 'id'), true);
            if ($index === false || $current[$index]['status'] !== 'approved') {
                throw new AllocationProblem('registry_invalid');
            }
            $aliases = $current[$index]['aliases'];
            if ($action === 'retire') {
                $key = array_search($data['alias'], $aliases, true);
                if ($key === false) {
                    throw new AllocationProblem('registry_invalid');
                }
                array_splice($aliases, $key, 1);
            } else {
                array_push($aliases, ...$data['aliases']);
            }
            $next[$index]['aliases'] = $aliases;
        }
        // Imported revision numbers never choose the revision of a changed concept.
        $byId = collect($current)->keyBy('id');
        foreach ($next as &$concept) {
            $old = $byId->get($concept['id']);
            $concept['revision'] = $old['revision'] ?? 1;
            if ($old && $concept != $old) {
                $concept['revision']++;
            }
        }
        unset($concept);
        if ($next == $current) {
            throw new AllocationProblem('registry_invalid');
        }
        $snapshot = json_encode(['parent' => $data['base'], 'concepts' => $next], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $revision = substr(hash('sha256', $snapshot), 0, 32);
        $this->concepts(['registry_version' => $revision, 'registry_snapshot' => $snapshot]);

        return DB::transaction(function () use ($program, $actor, $data, $revision, $snapshot, $action) {
            $this->assessments->authorize($program, $actor, true);
            if (self::active(true)['registry_version'] !== $data['base']) {
                throw new AllocationProblem('review_stale');
            }
            if (isset($data['case_id'])) {
                $detail = $this->openCase($program, $actor, $data);
                $domain = $detail['case']->rule === 'required_majors' ? 'major' : 'skill';
                if ($action !== 'alias' || ! str_starts_with($data['concept'], $domain.'.')) {
                    throw new AllocationProblem('registry_invalid');
                }
            }
            $id = DB::table('matching_terminology')->insertGetId([
                'program_id' => $program, 'case_id' => $data['case_id'] ?? null, 'proposed_by' => $actor,
                'action' => $action, 'base' => $data['base'], 'revision' => $revision, 'snapshot' => $snapshot,
                'reason' => $data['reason'], 'created_at' => now(),
            ]);
            $this->audit->mutation(UserRole::TRAINING_TEAM, 'create', 'matching_terminology', $id, $program);

            return ['id' => $id, 'revision' => $revision];
        }, 3);
    }

    private function openCase(int $program, int $actor, array $data): array
    {
        $detail = $this->reviews->review($program, $actor, $data['case_id']);
        $case = $detail['case'];
        if ($detail['pair_status'] !== 'unresolved' || $case->status !== 'open'
            || ! in_array($case->rule, ['required_majors', 'must_have_keywords'], true)
            || $case->version !== (int) $data['version'] || $case->fingerprint !== $data['fingerprint']) {
            throw new AllocationProblem('review_stale');
        }

        return $detail;
    }

    private static function requirements(Position $position): string
    {
        return AssessmentBatch::digest([$position->embedding_revision, $position->matchingConstraints()]);
    }

    public static function exceptions(int $program, Collection $positions): Collection
    {
        $positions = $positions->keyBy('id');

        return DB::table('matching_major_exceptions')->where('program_id', $program)->whereNull('revoked_at')
            ->orderBy('id')->get()->filter(fn ($row) => isset($positions[$row->position_id])
                && self::requirements($positions[$row->position_id]) === $row->requirements);
    }

    public function exception(int $program, int $actor, array $data): array
    {
        return DB::transaction(function () use ($program, $actor, $data) {
            $cycle = $this->assessments->authorize($program, $actor, true);
            $revoke = $data['action'] === 'revoke';
            if ($revoke) {
                $id = $data['exception_id'];
                if (! DB::table('matching_major_exceptions')->where('program_id', $program)->where('id', $id)
                    ->whereNull('revoked_at')->update(['revoked_by' => $actor, 'revoked_at' => now(), 'revocation_reason' => $data['reason']])) {
                    throw new AllocationProblem('review_stale');
                }
            } else {
                $detail = $this->openCase($program, $actor, $data);
                $case = $detail['case'];
                $term = $detail['evidence']['declared'];
                if ($case->rule !== 'required_majors' || $case->review_reason !== 'unresolved_major'
                    || ! is_string($term) || blank($term) || mb_strlen($term) > 255) {
                    throw new AllocationProblem('registry_invalid');
                }
                $position = $cycle->positions()->where('enabled', true)->lockForUpdate()->findOrFail($case->position_id);
                $id = DB::table('matching_major_exceptions')->insertGetId([
                    'program_id' => $program, 'position_id' => $position->id, 'case_id' => $case->id,
                    'requirements' => self::requirements($position), 'major' => $term,
                    'actor_id' => $actor, 'reason' => $data['reason'], 'created_at' => now(),
                ]);
            }
            $this->audit->mutation(UserRole::TRAINING_TEAM, $revoke ? 'delete' : 'create', 'matching_major_exception', $id, $program);

            Recommendations::queue($program);

            return ['assessment_id' => $this->assessments->enqueueLocked($cycle, $actor)];
        }, 3);
    }
}

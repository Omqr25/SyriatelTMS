<?php

namespace App\Services\Matching;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MatchingReviews
{
    public function __construct(private MatchingAssessments $assessments) {}

    public function listing(int $programId, int $actor, int $perPage, ?array $filters = null): array
    {
        return DB::transaction(function () use ($programId, $actor, $perPage, $filters) {
            $program = $this->assessments->authorize($programId, $actor, false);
            $latest = DB::table('matching_assessments')->where('program_id', $programId)->latest('id')->first();
            if (! $latest) {
                throw new AllocationProblem('assessment_required');
            }
            if ($latest->status === 'failed') {
                throw new AllocationProblem($latest->error, 409, ['assessment_id' => $latest->id]);
            }
            $info = [
                'assessment_id' => $latest->id, 'status' => $latest->status,
                'policy_version' => $latest->policy_version, 'registry_version' => $latest->registry_version,
            ];
            if ($latest->status === 'queued') {
                return $info;
            }
            $this->assessments->currentInputs($latest, $program, false);
            $pairs = DB::table('matching_pairs')->where('assessment_id', $latest->id)
                ->selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state');
            $counts = [
                'pairs' => $pairs->sum(), 'review_pairs' => $pairs['needs_review'] ?? 0,
                'eligible' => $pairs['eligible'] ?? 0, 'ineligible' => $pairs['ineligible'] ?? 0,
                'approved' => 0, 'declined' => 0, 'unresolved' => 0, 'open_rules' => 0,
            ];
            $affected = [];
            $groups = $this->cases($latest->id)->select('c.pair_id', 'p.application_id', 'c.status')
                ->selectRaw('count(*) as total')->groupBy('c.pair_id', 'p.application_id', 'c.status')
                ->get()->groupBy('pair_id');
            foreach ($groups as $group) {
                $state = self::outcome($group->pluck('status')->all());
                $counts[$state]++;
                if ($state === 'unresolved') {
                    $affected[$group->first()->application_id] = true;
                    $counts['open_rules'] += $group->firstWhere('status', 'open')->total;
                }
            }
            if ($groups->count() !== $counts['review_pairs']) {
                throw new AllocationProblem('assessment_failed', 409);
            }
            $counts['affected_applicants'] = count($affected);
            $query = $this->cases($latest->id);
            $columns = ['c.*', 'p.application_id', 'p.position_id'];
            if ($filters !== null) {
                $this->filterQueue($query, $programId, $filters);
                $columns = [...$columns, 'a.full_name as applicant', 'pos.title as position_title',
                    'r.position_title as last_suggestion'];
            }
            $page = $query->orderBy('c.id')->paginate($perPage, $columns);
            foreach ($page as $case) {
                $case->keyword_index = $case->keyword_index === -1 ? null : $case->keyword_index;
                $case->pair_status = self::outcome($groups[$case->pair_id]->pluck('status')->all());
            }

            return [...$info, 'counts' => $counts, 'cases' => $page->items(), 'pagination' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'total' => $page->total(), 'per_page' => $page->perPage(),
            ]];
        });
    }

    private function filterQueue(Builder $query, int $programId, array $filters): void
    {
        $run = DB::table('allocation_runs')->where('program_id', $programId)
            ->where('status', 'completed')->max('id');
        $query->join('applications as a', 'a.id', '=', 'p.application_id')
            ->join('positions as pos', 'pos.id', '=', 'p.position_id')
            ->leftJoin('allocation_results as r', fn ($join) => $join->on('r.application_id', '=', 'p.application_id')
                ->where('r.run_id', $run))
            ->where('a.training_program_id', $programId)->where('pos.training_program_id', $programId);
        foreach (['position_id' => 'p.position_id', 'rule' => 'c.rule', 'status' => 'c.status'] as $key => $column) {
            if (isset($filters[$key])) {
                $query->where($column, $filters[$key]);
            }
        }
        if (isset($filters['search'])) {
            $query->where(function ($q) use ($filters) {
                foreach (['a.full_name', 'a.academic_major', 'a.field_of_study', 'pos.title'] as $column) {
                    $q->orWhereRaw("INSTR(LOWER($column), LOWER(?)) > 0", [$filters['search']]);
                }
            });
        }
    }

    private function cases(int $assessmentId): Builder
    {
        return DB::table('matching_cases as c')->join('matching_pairs as p', 'p.id', '=', 'c.pair_id')
            ->where('p.assessment_id', $assessmentId);
    }

    public static function outcome(array $statuses): string
    {
        return in_array('declined', $statuses, true) ? 'declined'
            : (in_array('open', $statuses, true) ? 'unresolved' : 'approved');
    }

    public function review(int $programId, int $actor, int $caseId, ?array $decision = null): array
    {
        return DB::transaction(function () use ($programId, $actor, $caseId, $decision) {
            $write = $decision !== null;
            $program = $this->assessments->authorize($programId, $actor, $write);
            $latest = DB::table('matching_assessments')->where('program_id', $programId)->latest('id')->first();
            if (! $latest || $latest->status !== 'completed') {
                throw new AllocationProblem('assessment_required');
            }
            $case = $this->cases($latest->id)->where('c.id', $caseId)
                ->when($write, fn ($q) => $q->lockForUpdate())
                ->first(['c.*', 'p.application_id', 'p.position_id', 'p.rules']);
            if (! $case) {
                throw new AllocationProblem('review_stale');
            }
            $batch = $this->assessments->currentInputs($latest, $program, $write);
            if ($write) {
                $version = $case->version;
                $this->record($case, $actor, $decision);
                if ($case->version !== $version) {
                    Recommendations::queue($programId, $case->application_id);
                }
            }

            $siblings = DB::table('matching_cases')->where('pair_id', $case->pair_id)->get();
            $case->keyword_index = $case->keyword_index === -1 ? null : $case->keyword_index;
            $rules = json_decode($case->rules, true, flags: JSON_THROW_ON_ERROR);
            unset($case->rules);
            foreach ($rules as &$rule) {
                if ($rule['state'] !== 'needs_review') {
                    continue;
                }
                $sibling = $siblings->where('rule', $rule['rule'])->sole('keyword_index', $rule['keyword_index'] ?? -1);
                if ($sibling->id === $caseId) {
                    $case->evidence_source = $rule['evidence_source'];
                    $case->review_reason = $rule['reason'];
                }
                $rule['case_id'] = $sibling->id;
                $rule['resolution'] = $sibling->status;
                if ($sibling->status !== 'open') {
                    $rule['state'] = $sibling->status === 'approved' ? 'eligible' : 'ineligible';
                    $rule['reason'] = 'hr_'.$sibling->status;
                }
            }
            unset($rule);
            $primary = collect($rules)->firstWhere('state', 'ineligible') ?? collect($rules)->firstWhere('state', 'needs_review');

            return [
                'assessment_id' => $latest->id, ...$batch->pins,
                'case' => $case, 'evidence' => $batch->evidence($case),
                'pair_status' => self::outcome($siblings->pluck('status')->all()),
                'state' => $primary['state'] ?? 'eligible', 'primary_reason' => $primary['rule'] ?? null, 'rules' => $rules,
                'history' => DB::table('matching_decisions')->where('case_id', $caseId)->orderBy('version')->get(),
            ];
        }, 3);
    }

    private function record(object $case, int $actor, array $decision): void
    {
        if (! hash_equals($case->fingerprint, $decision['fingerprint'])) {
            throw new AllocationProblem('review_stale');
        }
        $event = [
            'case_id' => $case->id, 'version' => (int) $decision['version'] + 1, 'actor_id' => $actor,
            'reason' => $decision['reason'], 'action' => $decision['action'],
        ];
        if ($case->version === $event['version']) {
            $last = DB::table('matching_decisions')->where('case_id', $case->id)->where('version', $case->version)->first();
            if ($last && $last->actor_id === $actor && $last->action === $event['action'] && $last->reason === $event['reason']) {
                return;
            }
        }
        $allowed = $case->status === 'open' ? ['approve', 'decline'] : ['reopen'];
        if ($case->version !== (int) $decision['version'] || ! in_array($event['action'], $allowed, true)) {
            throw new AllocationProblem('review_stale');
        }
        $case->status = match ($event['action']) {
            'approve' => 'approved', 'decline' => 'declined', 'reopen' => 'open',
        };
        $case->version++;
        $case->updated_at = now()->toDateTimeString();
        DB::table('matching_decisions')->insert([...$event, 'pair_id' => $case->pair_id, 'created_at' => now()]);
        DB::table('matching_cases')->where('id', $case->id)->update([
            'status' => $case->status, 'version' => $case->version, 'updated_at' => $case->updated_at,
        ]);
    }
}

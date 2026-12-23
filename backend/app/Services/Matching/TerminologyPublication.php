<?php

namespace App\Services\Matching;

use App\Enums\TrainingProgramOperation;
use App\Enums\UserRole;
use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use App\Services\Audit\SecurityAudit;
use App\Services\MatchingServiceClient;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Support\Facades\DB;

final class TerminologyPublication
{
    public function __construct(
        private MatchingAssessments $assessments,
        private MatchingServiceClient $client,
        private SecurityAudit $audit,
    ) {}

    public function review(int $program, int $actor, int $id, ?string $confirmation): array
    {
        if (! MatchingTerminology::publisher($actor)) {
            throw new AllocationProblem('publication_forbidden', 403);
        }
        $change = DB::table('matching_terminology')->where('program_id', $program)->find($id);
        if (! $change || $change->published_from !== null) {
            throw new AllocationProblem('review_stale');
        }
        if ($change->proposed_by === $actor) {
            throw new AllocationProblem('second_reviewer', 403);
        }
        $pin = MatchingTerminology::pin($change);
        $validation = $this->client->registry($pin);
        if (($validation['registry_version'] ?? null) !== $change->revision) {
            throw new AllocationProblem('registry_invalid');
        }
        if ($confirmation === null) {
            return $this->evaluate($program, $actor, $change, null);
        }

        return DB::transaction(fn () => $this->evaluate($program, $actor, $change, $confirmation), 3);
    }

    private function evaluate(int $program, int $actor, object $change, ?string $confirmation): array
    {
        $write = $confirmation !== null;
        // A global publication serializes with every reviewed cycle, in stable lock order.
        $ids = array_map('intval', explode(',', config('services.matching.review_programs')));
        $cycles = TrainingProgram::whereIn('id', $ids)->orderBy('id')
            ->when($write, fn ($q) => $q->lockForUpdate())->get();
        $this->assessments->authorize($program, $actor, $write);
        $active = MatchingTerminology::active($write);
        if ($active['registry_version'] !== $change->base
            || ! MatchingAssessments::activeReviewer($change->proposed_by, $write)) {
            throw new AllocationProblem('review_stale');
        }
        $scope = [$program, $actor, $change->id, $change->revision];
        $reassess = $affected = $changes = [];
        $added = $removed = $evaluated = 0;
        foreach ($cycles as $cycle) {
            if (app(ProgramLifecycleGuard::class)->denial($cycle, TrainingProgramOperation::Recruit)) {
                continue;
            }
            $latest = DB::table('matching_assessments')->where('program_id', $cycle->id)
                ->when($write, fn ($q) => $q->lockForUpdate())->latest('id')->first();
            if (! $latest) {
                continue;
            }
            if ($latest->status !== 'completed') {
                throw new AllocationProblem($latest->status === 'queued' ? 'assessment_pending' : 'assessment_failed');
            }
            $batch = $this->assessments->currentInputs($latest, $cycle, $write);
            $cases = DB::table('matching_cases as c')->join('matching_pairs as p', 'p.id', '=', 'c.pair_id')
                ->where('p.assessment_id', $latest->id)->orderBy('c.id')->get(['c.id', 'c.version', 'c.status', 'c.pair_id']);
            $scope[] = [$cycle->id, $latest->id, $batch->fingerprint, $cases, $cycle->matching_lock_revision,
                $batch->inputs['applications']->pluck('full_name', 'id')->all()];
            $reassess[] = $cycle;
            if ($write) {
                continue;
            }
            $response = $this->client->previewRegistry([
                ...$batch->payload(), ...MatchingTerminology::pin($change),
                'previous' => $active, 'weights' => AllocationRun::SCORING_CONFIGURATION['weights'],
            ]);
            if (($response['previous_version'] ?? null) !== $change->base) {
                throw new AllocationProblem('invalid_response');
            }
            $rows = $batch->validate($response, $change->revision);
            $groups = $cases->groupBy('pair_id');
            $evaluated += count($batch->inputs['applications']);
            $names = $batch->inputs['applications']->pluck('full_name', 'id');
            foreach (DB::table('matching_pairs')->where('assessment_id', $latest->id)->get() as $pair) {
                $a = $pair->application_id;
                $p = $pair->position_id;
                $key = "$a:$p";
                $new = $rows[$key] ?? throw new AllocationProblem('review_stale');
                unset($rows[$key]);
                $before = $pair->state;
                if ($before === 'needs_review') {
                    $before = match (MatchingReviews::outcome($groups[$pair->id]->pluck('status')->all())) {
                        'approved' => 'eligible', 'declined' => 'ineligible', default => 'needs_review',
                    };
                }
                if (! $new['score_changed'] && $before === $new['state'] && json_decode($pair->rules, true) == json_decode($new['rules'], true)
                    && ! $groups->get($pair->id)?->where('status', '!=', 'open')->count()) {
                    continue;
                }
                $affected[$a] = true;
                $added += (int) ($before !== 'ineligible' && $new['state'] === 'ineligible');
                $removed += (int) ($before === 'ineligible' && $new['state'] !== 'ineligible');
                if ($cycle->id === $program) {
                    $changes[] = ['applicant' => $names[$a], 'position' => $batch->inputs['positions'][$p]['title'],
                        'before' => $before, 'after' => $new['state'], 'score_changed' => $new['score_changed']];
                }
            }
            if ($rows) {
                throw new AllocationProblem('review_stale');
            }
        }
        $token = hash_hmac('sha256', AssessmentBatch::digest($scope), config('app.key'));
        if (! $write) {
            $this->audit->access('view', 'matching_terminology', $change->id, $program);

            return ['confirmation' => $token, 'evaluated' => $evaluated, 'affected' => count($affected),
                'added' => $added, 'removed' => $removed, 'changes' => $changes, 'collisions' => 0];
        }
        if (! hash_equals($token, $confirmation) || ! DB::table('matching_terminology')
            ->where('id', $change->id)->whereNull('published_from')->where('revision', $change->revision)
            ->update(['published_from' => $change->base, 'approved_by' => $actor, 'published_at' => now()])) {
            throw new AllocationProblem('review_stale');
        }
        $this->audit->mutation(UserRole::TRAINING_TEAM, 'decide', 'matching_terminology', $change->id, $program);
        foreach ($cycles as $cycle) {
            Recommendations::queue($cycle->id);
        }
        foreach ($reassess as $cycle) {
            $this->assessments->enqueueLocked($cycle, $actor);
        }

        return ['registry_version' => $change->revision, 'queued' => count($reassess)];
    }
}

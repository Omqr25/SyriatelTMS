<?php

namespace App\Services\Matching;

use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use Illuminate\Support\Facades\DB;

/** Rebuilt under the program lock at queue, solve and commit. No HTTP inside the transaction. */
final class GenerationReview
{
    public array $pairs = [];

    public array $evidence = [];

    public array $failures = [];

    public array $locks = [];

    public array $snapshot;

    private array $versions = [];

    private ?string $lockError = null;

    private function __construct(public readonly AssessmentBatch $batch) {}

    public static function capture(TrainingProgram $program, ?int $actor = null, bool $write = false): ?self
    {
        $latest = DB::table('matching_assessments')->where('program_id', $program->id)
            ->when($write, fn ($q) => $q->lockForUpdate())->latest('id')->first();
        // Removing a cycle or disabling the evaluator must never restore legacy exclusions.
        if (! $latest && ! MatchingAssessments::listed($program->id)) {
            return null;
        }
        if (! MatchingAssessments::queueVisible($program->id) || config('services.matching.review_only')) {
            throw new AllocationProblem('generation_paused');
        }
        $assessments = app(MatchingAssessments::class);
        if ($actor !== null) {
            $assessments->authorize($program->id, $actor, $write);
        }
        if (! $latest) {
            throw new AllocationProblem('assessment_required');
        }
        if ($latest->status !== 'completed') {
            throw new AllocationProblem($latest->status === 'queued' ? 'assessment_pending' : ($latest->error ?: 'assessment_failed'));
        }
        $review = new self($assessments->currentInputs($latest, $program, $write));
        $review->readPairs($latest, $write);
        $review->readLocks($program, $write);
        $review->snapshot['snapshot_version'] = AssessmentBatch::digest([
            // Detect a lock added and removed again while the solver was running.
            $program->matching_lock_revision, $latest->fingerprint, $review->snapshot, $review->versions,
            $review->batch->inputs['applications']->pluck('full_name', 'id')->all(),
            AllocationRun::SCORING_CONFIGURATION,
        ]);

        return $review;
    }

    public static function forRun(TrainingProgram $program, AllocationRun $run, bool $write = true): ?self
    {
        $review = self::capture($program, $run->created_by, $write);
        if ($review?->snapshot != $run->review_snapshot
            || ($review && (array_diff_key($run->scoring_configuration, array_flip(['input_fingerprint', 'persisted_scores'])) != AllocationRun::SCORING_CONFIGURATION
                || $run->weights_version !== AllocationRun::WEIGHTS_VERSION))) {
            throw new AllocationProblem('run_stale');
        }
        $review?->requireReady();

        return $review;
    }

    public function requireReady(bool $savingLock = false): void
    {
        if ($this->snapshot['unresolved']) {
            throw new AllocationProblem('reviews_pending');
        }
        if (! $savingLock && $this->lockError) {
            throw new AllocationProblem($this->lockError);
        }
    }

    public static function readiness(TrainingProgram $program): ?array
    {
        try {
            $review = self::capture($program);
            if (! $review) {
                return null;
            }
            $summary = $review->snapshot;
            unset($summary['locks']);

            return [...$summary, 'status' => 'completed',
                'block' => $summary['unresolved'] ? 'reviews_pending' : $review->lockError];
        } catch (AllocationProblem $error) {
            return [
                'status' => match ($error->reason) {
                    'assessment_required' => 'missing', 'assessment_pending' => 'queued',
                    'review_stale' => 'stale', 'generation_paused' => 'paused', default => 'failed',
                },
                'block' => $error->reason, 'snapshot_version' => null, 'unresolved' => null,
                'open_rules' => null, 'affected_applicants' => null,
            ];
        }
    }

    private function readPairs(object $latest, bool $write): void
    {
        $inputs = $this->batch->inputs;
        $pairs = DB::table('matching_pairs')->where('assessment_id', $latest->id)->orderBy('id')
            ->when($write, fn ($q) => $q->sharedLock())->get();
        $cases = DB::table('matching_cases as c')->join('matching_pairs as p', 'p.id', '=', 'c.pair_id')
            ->where('p.assessment_id', $latest->id)
            ->leftJoin('matching_decisions as d', fn ($j) => $j->on('d.case_id', 'c.id')->on('d.version', 'c.version'))
            ->when($write, fn ($q) => $q->sharedLock())
            ->get(['c.*', 'd.id as event', 'd.action'])->keyBy(fn ($c) => "$c->pair_id:$c->rule:$c->keyword_index");
        $counts = ['approved' => 0, 'declined' => 0, 'unresolved' => 0, 'open_rules' => 0];
        $affected = [];
        foreach ($pairs as $pair) {
            $a = $pair->application_id;
            $p = $pair->position_id;
            if (! isset($inputs['candidates'][$a], $inputs['positions'][$p])) {
                throw new AllocationProblem('review_stale');
            }
            $rules = json_decode($pair->rules, true, flags: JSON_THROW_ON_ERROR);
            $statuses = $resolutions = $history = $failed = [];
            $this->versions[$a][$p] = [$pair->fingerprint, $pair->state, $pair->rules];
            foreach ($rules as $rule) {
                $case = null;
                if ($pair->state === 'needs_review' && $rule['state'] === 'needs_review') {
                    $index = $rule['keyword_index'] ?? -1;
                    $case = $cases->pull($pair->id.':'.$rule['rule'].':'.$index);
                    if (! $case || $case->fingerprint !== AssessmentBatch::digest([$pair->fingerprint, $rule['rule'], $rule['keyword_index']])
                        || $case->action !== match ($case->status) {
                            'approved' => 'approve', 'declined' => 'decline', 'open' => $case->version ? 'reopen' : null,
                        }) {
                        throw new AllocationProblem('review_stale');
                    }
                    $statuses[] = $case->status;
                    $this->versions[$a][$p][] = [$case->id, $case->version, $case->status, $case->event];
                }
                $resolutions[] = $case && $case->status !== 'open' ? $case->status : null;
                if ($rule['state'] === 'ineligible' || $case?->status === 'declined') {
                    $failed[] = $rule['rule'];
                }
                $evidence = $this->batch->evidence((object) ['application_id' => $a, 'position_id' => $p, ...$rule]);
                $history[] = [...$rule, 'resolution' => $case?->status, 'decision_id' => $case?->event,
                    'declared' => $evidence['declared'], 'required' => $evidence['required']];
            }
            if ($pair->state === 'needs_review') {
                if (! $statuses) {
                    throw new AllocationProblem('review_stale');
                }
                $outcome = MatchingReviews::outcome($statuses);
                $counts[$outcome]++;
                if ($outcome === 'unresolved') {
                    $counts['open_rules'] += array_count_values($statuses)['open'];
                    $affected[$a] = true;
                }
            }
            $this->pairs["$a:$p"] = ['assessment' => [
                ...$this->batch->pins, 'candidate_id' => (string) $a, 'position_id' => (string) $p,
                'state' => $pair->state, 'primary_reason' => $pair->primary_reason, 'rules' => $rules,
            ], 'resolutions' => $resolutions];
            if ($failed) {
                $this->failures[$a][$p] = $failed;
            }
            $unresolved = in_array('open', $statuses, true);
            $this->evidence[$a][$p] = [
                'state' => $failed ? 'ineligible' : ($unresolved ? 'needs_review' : 'eligible'), 'rules' => $history,
            ];
        }
        if ($cases->isNotEmpty() || count($this->pairs) !== count($inputs['candidates']) * count($inputs['positions'])) {
            throw new AllocationProblem('review_stale');
        }
        $this->snapshot = [...$this->batch->pins, 'assessment_id' => $latest->id,
            ...$counts, 'affected_applicants' => count($affected), 'locks' => []];
    }

    public function lockVersion(int $application, int $position): string
    {
        return AssessmentBatch::digest([$this->versions[$application][$position], AllocationRun::SCORING_CONFIGURATION]);
    }

    private function readLocks(TrainingProgram $program, bool $write): void
    {
        $seats = \App\Services\Training\EnrollmentPlacements::reserved($program->id);
        $locks = AllocationLock::where('program_id', $program->id)->orderBy('application_id')
            ->when($write, fn ($q) => $q->lockForUpdate())->get();
        $authorized = [];
        foreach ($locks as $lock) {
            $a = $lock->application_id;
            $p = $lock->position_id;
            $check = $lock->review_check;
            $score = $check['score'] ?? null;
            $seats[$p] = ($seats[$p] ?? 0) + 1;
            if (! isset($this->pairs["$a:$p"]) || $seats[$p] > $this->batch->inputs['positions'][$p]['max_seats']) {
                $this->lockError = 'invalid_locks';

                continue;
            }
            $exception = isset($this->failures[$a][$p]) || $score < AllocationRun::SCORING_CONFIGURATION['min_match_threshold'];
            if (($check['version'] ?? null) !== $this->lockVersion($a, $p) || ! is_numeric($score)
                || ! $lock->locked_by || $exception !== filled($lock->override_reason)
                || $exception !== filled($check['confirmed_at'] ?? null)) {
                $this->lockError = 'lock_stale';

                continue;
            }
            $authorized[$lock->locked_by] ??= MatchingAssessments::activeReviewer($lock->locked_by, $write);
            if (! $authorized[$lock->locked_by]) {
                $this->lockError = 'lock_stale';

                continue;
            }
            $this->locks[] = ['candidate_id' => (string) $a, 'position_id' => (string) $p,
                'checked_score' => $score, 'confirmed_exception' => $exception];
            $this->snapshot['locks'][] = [
                ...$check, 'application_id' => $a, 'position_id' => $p, 'actor' => $lock->locked_by,
                'reason' => $lock->override_reason, 'failed_rules' => $this->failures[$a][$p] ?? [],
            ];
        }
    }
}

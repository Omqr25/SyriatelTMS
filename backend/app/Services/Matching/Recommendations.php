<?php

namespace App\Services\Matching;

use App\Enums\TrainingProgramOperation;
use App\Jobs\MatchApplicationJob;
use App\Jobs\ReconcileRecommendationsJob;
use App\Models\AllocationRun;
use App\Models\Application;
use App\Models\TrainingProgram;
use App\Services\MatchingServiceClient;
use App\Services\Training\ProgramLifecycleGuard;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class Recommendations
{
    public function __construct(private ProgramLifecycleGuard $lifecycle) {}

    public static function queue(int $programId, ?int $applicationId = null): void
    {
        if (! MatchingServiceClient::configured()) {
            return;
        }
        DB::afterCommit(static function () use ($programId, $applicationId) {
            try {
                if ($applicationId === null) {
                    ReconcileRecommendationsJob::dispatch($programId);
                } else {
                    Bus::dispatch(new MatchApplicationJob($programId, $applicationId));
                }
            } catch (Throwable $error) {
                Log::warning('Recommendation dispatch failed.', [
                    'program_id' => $programId, 'application_id' => $applicationId, 'exception' => $error::class,
                ]);
            }
        });
    }

    private function rows(int $programId, int $applicationId): Builder
    {
        return DB::table('matching_recommendations')
            ->where('program_id', $programId)->where('application_id', $applicationId);
    }

    private function snapshot(int $programId, int $applicationId, bool $lock): ?RecommendationSnapshot
    {
        $program = TrainingProgram::when($lock, fn ($q) => $q->sharedLock())->find($programId);
        if (! $program || $this->lifecycle->denial($program, TrainingProgramOperation::Recruit)) {
            return null;
        }
        try {
            return new RecommendationSnapshot($program, $applicationId, $lock);
        } catch (AllocationProblem) {
            // Incomplete or incompatible indexes need ingestion/embedding before scoring.
            return null;
        }
    }

    private function current(Collection $rows, RecommendationSnapshot $snapshot): bool
    {
        return $rows->count() === count($snapshot->batch->inputs['positions'])
            && $rows->every(fn ($row) => isset($snapshot->batch->inputs['positions'][$row->position_id])
                && ProgramRecommendations::matches($row, $snapshot->fingerprint, $snapshot->batch->inputs['model'], $snapshot->batch->pins)
                && $row->generation === $rows->first()->generation && $row->status === $rows->first()->status);
    }

    private function due(Collection $rows, RecommendationSnapshot $snapshot): bool
    {
        return ! $this->current($rows, $snapshot)
            || ($rows->first()->status === 'completed' && ! $rows->every(ProgramRecommendations::valid(...)))
            || $rows->contains(fn ($row) => $row->status !== 'completed'
                && $row->updated_at < now()->subMinutes(20)->toDateTimeString());
    }

    public function reconcile(int $programId): void
    {
        $program = DB::transaction(function () use ($programId) {
            $program = TrainingProgram::sharedLock()->find($programId);
            if (! $program || $this->lifecycle->denial($program, TrainingProgramOperation::Recruit)) {
                return null;
            }
            $enabled = $program->positions()->where('enabled', true)->select('id');
            DB::table('matching_recommendations')->where('program_id', $programId)
                ->whereNotIn('position_id', $enabled)->delete();

            if (! $enabled->exists() || $enabled->where('embedding_status', '!=', 'completed')->exists()) {
                return null;
            }

            return $program;
        }, 3);
        if (! $program) {
            return;
        }
        $program->applications()->eligibleForMatching()->withStoredCv()->where('extraction_status', 'completed')
            ->select('id')->eachById(function ($application) use ($programId) {
                $rows = $this->rows($programId, $application->id)
                    ->get();
                if ($rows->isEmpty()) {
                    self::queue($programId, $application->id);

                    return;
                }
                $snapshot = $this->snapshot($programId, $application->id, false);
                if ($snapshot && $this->due($rows, $snapshot)) {
                    self::queue($programId, $application->id);
                }
            });
    }

    public function claim(MatchApplicationJob $job): ?RecommendationSnapshot
    {
        return DB::transaction(function () use ($job) {
            $snapshot = $this->snapshot($job->programId, $job->applicationId, true);
            if (! $snapshot) {
                return null;
            }
            $query = $this->rows($job->programId, $job->applicationId);
            $rows = $query->lockForUpdate()->get();
            if (! $this->due($rows, $snapshot)
                && ($rows->first()->generation !== $job->generation || $rows->first()->status === 'completed')) {
                return null;
            }
            $inputs = $snapshot->batch->inputs;
            $ids = array_keys($inputs['positions']);
            $query->whereNotIn('position_id', $ids)->delete();
            $values = [
                'program_id' => $job->programId, 'application_id' => $job->applicationId,
                'generation' => $job->generation, 'input_fingerprint' => $snapshot->fingerprint,
                'model_version' => $inputs['model'], 'weights_version' => AllocationRun::WEIGHTS_VERSION,
                ...$snapshot->batch->pins,
                'status' => $rows->contains(fn ($row) => $row->computed_at !== null || $row->status === 'stale')
                    ? 'stale' : 'pending',
                'computed_at' => null, 'score' => null, 'score_breakdown' => null,
                'eligibility' => null, 'evidence' => null, 'explanation' => null,
                'updated_at' => now(),
            ];
            DB::table('matching_recommendations')->upsert(
                array_map(fn ($id) => ['position_id' => $id, 'created_at' => now(), ...$values], $ids),
                ['program_id', 'application_id', 'position_id'], array_keys($values),
            );

            return $snapshot;
        }, 3);
    }

    private function outstanding(MatchApplicationJob $job): Builder
    {
        return $this->rows($job->programId, $job->applicationId)
            ->where('generation', $job->generation)->whereIn('status', ['pending', 'stale']);
    }

    public function complete(MatchApplicationJob $job, string $fingerprint, array $results): void
    {
        DB::transaction(function () use ($job, $fingerprint, $results) {
            $current = $this->snapshot($job->programId, $job->applicationId, true);
            if (! $current || $current->fingerprint !== $fingerprint) {
                return;
            }
            $outstanding = $this->outstanding($job)->where('input_fingerprint', $fingerprint);
            if ($outstanding->lockForUpdate()->get()->count() !== count($results)) {
                return;
            }
            foreach ($results as $positionId => $values) {
                (clone $outstanding)->where('position_id', $positionId)->update([
                    ...$values, 'status' => 'completed', 'computed_at' => now(), 'updated_at' => now(),
                ]);
            }
        }, 3);
    }

    public function fail(MatchApplicationJob $job): void
    {
        DB::transaction(function () use ($job) {
            $current = $this->snapshot($job->programId, $job->applicationId, true);
            if ($current) {
                $this->outstanding($job)->where('input_fingerprint', $current->fingerprint)
                    ->update(['status' => 'failed', 'updated_at' => now()]);
            }
        }, 3);
    }

    public function details(TrainingProgram $program, Application $application): array
    {
        if (! $application->isEligibleForMatching() || ! $application->cv || ! MatchingServiceClient::configured()) {
            return ['status' => 'unavailable'];
        }
        $rows = $this->rows($program->id, $application->id)->get();
        $waiting = $rows->isEmpty() ? 'pending' : 'stale';
        try {
            $snapshot = new RecommendationSnapshot($program, $application->id);
        } catch (AllocationProblem $problem) {
            return ['status' => match ($problem->reason) {
                'no_positions' => 'empty',
                'applications_pending' => $waiting,
                'positions_not_ready' => $program->positions()->where('enabled', true)
                    ->where('embedding_status', 'failed')->exists() ? 'failed' : $waiting,
                default => 'failed',
            }];
        }
        if (! $this->current($rows, $snapshot)) {
            return ['status' => $waiting];
        }
        if ($rows->first()->status !== 'completed') {
            return ['status' => $rows->first()->status];
        }

        if (! $rows->every(ProgramRecommendations::valid(...))) {
            return ['status' => 'failed'];
        }

        $threshold = AllocationRun::SCORING_CONFIGURATION['min_match_threshold'];
        $review = null;
        $items = [];
        foreach ($rows as $row) {
            $position = $snapshot->batch->inputs['positions'][$row->position_id];
            $rules = json_decode($row->evidence, true, flags: JSON_THROW_ON_ERROR);
            $eligibility = $row->eligibility;
            $hardFailure = collect($rules)->contains('state', 'ineligible');
            foreach ($rules as &$rule) {
                $required = $position['constraints'][$rule['rule']];
                $rule['required'] = $rule['keyword_index'] === null ? $required : $required[$rule['keyword_index']];
                if ($rule['state'] !== 'needs_review' || $hardFailure) {
                    continue;
                }
                $review ??= $this->reviewStatus($program);
                // A formal assessment can expire independently of the individual scores.
                if ($review !== 'current') {
                    unset($rule['case_id'], $rule['version'], $rule['resolution']);
                    $eligibility = 'needs_review';
                }
            }
            unset($rule);
            $items[] = [
                'position_id' => $row->position_id, 'title' => $position['title'],
                'score' => (float) $row->score, 'eligibility' => $eligibility, 'rules' => $rules,
                'score_breakdown' => json_decode($row->score_breakdown, true, flags: JSON_THROW_ON_ERROR),
                'explanation' => json_decode($row->explanation, true, flags: JSON_THROW_ON_ERROR),
                'recommended' => $eligibility === 'eligible' && $row->score >= $threshold,
            ];
        }
        $ranked = collect($items)->sortBy([['recommended', 'desc'], ['score', 'desc'], ['position_id', 'asc']]);

        return [
            'status' => 'completed', 'program_name' => $program->name, 'threshold' => $threshold,
            'review' => $review, 'positions' => $ranked->values()->all(),
        ];
    }

    public function applicants(TrainingProgram $program, int $position): array
    {
        $total = $program->applications()->eligibleForMatching()->count();
        if (! $total) {
            return ['applicants' => [], 'incomplete' => 0, 'needs_review' => 0];
        }
        $threshold = AllocationRun::SCORING_CONFIGURATION['min_match_threshold'];
        try {
            [$inputs, $pins] = ProgramRecommendations::inputs($program);
        } catch (AllocationProblem $problem) {
            return ['applicants' => [], 'incomplete' => $total, 'warning' => $problem->reason];
        }

        [$current, $issues] = ProgramRecommendations::current($program, $inputs, $pins);
        $review = null;
        $results = [];
        $pending = 0;
        foreach ($inputs['applications'] as $application) {
            $row = $current[$application->id][$position] ?? null;
            if (! $row || $row->eligibility === 'ineligible') {
                continue;
            }
            $rules = json_decode($row->evidence, true, flags: JSON_THROW_ON_ERROR);
            if ($row->eligibility === 'needs_review' || (collect($rules)->contains('state', 'needs_review')
                && ($review ??= $this->reviewStatus($program)) !== 'current')) {
                $pending++;

                continue;
            }
            if ($row->score >= $threshold && $row->eligibility === 'eligible') {
                $results[] = [
                    'application_id' => $application->id, 'name' => $application->full_name,
                    'eligibility' => $row->eligibility, 'score' => (float) $row->score,
                    'score_breakdown' => json_decode($row->score_breakdown, true, flags: JSON_THROW_ON_ERROR),
                    'explanation' => json_decode($row->explanation, true, flags: JSON_THROW_ON_ERROR),
                ];
            }
        }

        return [
            'applicants' => collect($results)->sortBy([['score', 'desc'], ['application_id', 'asc']])->values(),
            'issues' => $issues, 'incomplete' => $total - count($current), 'needs_review' => $pending, 'threshold' => $threshold,
        ];
    }

    private function reviewStatus(TrainingProgram $program): string
    {
        if (! MatchingAssessments::queueVisible($program->id)) {
            return 'disabled';
        }
        $latest = DB::table('matching_assessments')->where('program_id', $program->id)->latest('id')->first();
        if ($latest?->status === 'queued') {
            return 'pending';
        }
        if ($latest?->status === 'completed') {
            try {
                app(MatchingAssessments::class)->currentInputs($latest, $program, false);

                return 'current';
            } catch (AllocationProblem) {
                return 'required';
            }
        }

        return 'required';
    }
}

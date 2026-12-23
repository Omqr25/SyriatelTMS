<?php

namespace App\Services\Matching;

use App\Enums\TrainingProgramOperation;
use App\Enums\UserRole;
use App\Jobs\RunAllocationJob;
use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use App\Services\Audit\SecurityAudit;
use App\Services\MatchingServiceClient;
use App\Services\Training\ProgramLifecycleGuard;
use App\Services\Training\EnrollmentPlacements;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class AllocationRuns
{
    public function readiness(TrainingProgram $program): array
    {
        return DB::transaction(function () use ($program) {
            $counts = $this->inputCounts($program);
            try {
                $review = GenerationReview::capture($program);
                $assessment = $review?->readiness();
            } catch (AllocationProblem $error) {
                return [...$counts, 'assessment' => [
                    'status' => match ($error->reason) {
                        'assessment_required' => 'missing', 'assessment_pending' => 'queued',
                        'review_stale' => 'stale', 'generation_paused' => 'paused', default => 'failed',
                    },
                    'block' => $error->reason, 'snapshot_version' => null, 'unresolved' => null,
                    'open_rules' => null, 'affected_applicants' => null,
                ]];
            }

            $block = null;
            if (empty($assessment['block'])) {
                try {
                    ProgramRecommendations::scores($program, $review);
                } catch (AllocationProblem $error) {
                    $block = $error->reason;
                }
            }

            return [...$counts, 'assessment' => $assessment, 'recommendation_block' => $block];
        });
    }

    private function inputCounts(TrainingProgram $program): array
    {
        $applications = $program->applications()->eligibleForMatching()->withStoredCv()
            ->groupBy('extraction_status')->selectRaw('extraction_status, count(*) as total')
            ->pluck('total', 'extraction_status');
        $positions = $program->positions()->where('enabled', true)
            ->groupBy('embedding_status')->selectRaw('embedding_status, count(*) as total')
            ->pluck('total', 'embedding_status');

        return [
            'applications' => [
                'completed' => (int) ($applications['completed'] ?? 0),
                'pending' => (int) ($applications['pending'] ?? 0),
                'needs_ocr' => (int) ($applications['needs_ocr'] ?? 0),
                'failed' => (int) ($applications['failed'] ?? 0),
                'without_cv' => $program->applications()->eligibleForMatching()
                    ->where(fn ($query) => $query->whereNull('cv')->orWhere('cv', ''))->count(),
            ],
            'positions' => [
                'total' => (int) $positions->sum(),
                'ready' => (int) ($positions['completed'] ?? 0),
                'pending' => (int) ($positions['pending'] ?? 0),
                'failed' => (int) ($positions['failed'] ?? 0),
            ],
        ];
    }

    public function queue(TrainingProgram $program, int $userId): AllocationRun
    {
        if (! MatchingServiceClient::configured()) {
            throw new AllocationProblem('matching_disabled', 503);
        }

        return DB::transaction(function () use ($program, $userId) {
            $program = TrainingProgram::query()->lockForUpdate()->findOrFail($program->id);
            app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);
            if (AllocationRun::forProgram($program->id)->inProgress()->exists()) {
                throw new AllocationProblem('run_in_progress');
            }

            $readiness = $this->inputCounts($program);
            if ($readiness['applications']['pending'] > 0) {
                throw new AllocationProblem('applications_pending');
            }
            if ($readiness['applications']['completed'] === 0) {
                throw new AllocationProblem('no_completed_applications');
            }
            if ($readiness['positions']['total'] === 0) {
                throw new AllocationProblem('no_positions');
            }
            if ($readiness['positions']['ready'] !== $readiness['positions']['total']) {
                throw new AllocationProblem('positions_not_ready');
            }

            $review = GenerationReview::capture($program, $userId, true);
            $review?->requireReady();
            $scores = ProgramRecommendations::scores($program, $review);
            $run = AllocationRun::create([
                'review_snapshot' => $review?->snapshot,
                'program_id' => $program->id,
                'created_by' => $userId,
                'status' => 'queued',
                'weights_version' => AllocationRun::WEIGHTS_VERSION,
                'scoring_configuration' => [...AllocationRun::SCORING_CONFIGURATION,
                    ...($scores ? ['recommendation_fingerprint' => AssessmentBatch::digest($scores)] : [])],
            ]);

            if ($review) {
                app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'create', 'allocation_run', $run->id, $program->id);
            }
            Bus::dispatch((new RunAllocationJob($run->id, app()->getLocale()))->beforeCommit());

            return $run;
        });
    }

    public function lock(
        TrainingProgram $program, int $applicationId, int $positionId, int $userId,
        ?string $confirmation = null, ?string $reason = null,
    ): AllocationLock {
        if (! MatchingServiceClient::configured()) {
            throw new AllocationProblem('matching_disabled', 503);
        }

        app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);
        $inputs = DB::transaction(fn () => $this->lockInputs($program, $applicationId, $positionId, $userId));
        $payload = $inputs['payload'];
        $version = $inputs['version'];
        // Keep network I/O outside the write transaction.
        try {
            $check = app(MatchingServiceClient::class)->checkLock($payload);
        } catch (MatchingServiceException) {
            throw new AllocationProblem('service_unavailable');
        }

        $rules = $check['failed_rules'] ?? null;
        $score = $check['score'] ?? null;
        if (! is_array($rules) || ! array_is_list($rules) || count(array_filter($rules, 'is_string')) !== count($rules)
            || (! is_int($score) && ! is_float($score)) || $score < 0 || $score > 1) {
            throw new AllocationProblem('invalid_response');
        }

        if ($version && (($check['model_version'] ?? null) !== $inputs['model'] || ($check['review_rules'] ?? null) !== []
            || ($check['pair'] ?? null) != $payload['reviewed_pair']['assessment'] || $rules !== $inputs['failed'])) {
            throw new AllocationProblem('invalid_response');
        }

        if ($pair = $inputs['recommendation']) {
            $score = $pair['score'];
            if ($pair['eligibility'] !== 'eligible' && ! $rules) {
                $rules = ['ineligible'];
            }
        }
        $threshold = AllocationRun::SCORING_CONFIGURATION['min_match_threshold'];
        $override = $rules !== [] || $score < $threshold;
        if ($override) {
            $token = hash_hmac('sha256', json_encode([$userId, $payload, $rules, $score, $threshold, $version, $inputs['recommendation'], $inputs['prior']], JSON_THROW_ON_ERROR), config('app.key'));
            if (blank($reason) || ! hash_equals($token, $confirmation ?? '')) {
                throw new AllocationProblem('override_required', 409, [
                    'failed_rules' => $rules, 'score' => $score, 'threshold' => $threshold, 'confirmation' => $token,
                ]);
            }
        }

        return DB::transaction(function () use ($program, $applicationId, $positionId, $userId, $inputs, $override, $reason, $version, $score) {
            $program = TrainingProgram::query()->lockForUpdate()->findOrFail($program->id);
            app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);
            $current = $this->lockInputs($program, $applicationId, $positionId, $userId, true);
            if ($current['payload'] !== $inputs['payload'] || $current['version'] !== $version || $current['prior'] !== $inputs['prior']
                || $current['recommendation'] !== $inputs['recommendation']) {
                throw new AllocationProblem('lock_inputs_changed');
            }

            $lock = AllocationLock::updateOrCreate(
                ['program_id' => $program->id, 'application_id' => $applicationId],
                ['position_id' => $positionId, 'locked_by' => $userId, 'override_reason' => $override ? $reason : null,
                    'review_check' => $version ? [
                        'version' => $version, 'score' => $score,
                        'confirmed_at' => $override ? now()->toISOString() : null,
                    ] : null],
            );
            if ($version) {
                DB::table('training_programs')->where('id', $program->id)->increment('matching_lock_revision');
                app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, $lock->wasRecentlyCreated ? 'create' : 'update',
                    'allocation_lock', $lock->id, $program->id);
            }

            return $lock->setRelation('application', $current['application'])->setRelation('position', $current['position']);
        });
    }

    private function lockInputs(TrainingProgram $program, int $applicationId, int $positionId, int $actor, bool $forUpdate = false): array
    {
        $review = GenerationReview::capture($program, $actor, $forUpdate);
        $review?->requireReady(savingLock: true);
        $application = $program->applications()->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($applicationId);
        $position = $program->positions()->where('enabled', true)->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($positionId);
        if (! $application->isEligibleForMatching() || $application->extraction_status !== 'completed' || blank($application->cv)) {
            throw new AllocationProblem('application_not_ready');
        }
        if ($position->embedding_status !== 'completed') {
            throw new AllocationProblem('position_not_ready');
        }
        if ($application->embedding_model_version !== $position->embedding_model_version) {
            throw new AllocationProblem('embedding_version_mismatch');
        }

        $otherLocks = EnrollmentPlacements::locked($program->id, $applicationId)[$positionId] ?? 0;
        if ($otherLocks + (EnrollmentPlacements::reserved($program->id)[$positionId] ?? 0) >= $position->max_seats) {
            throw new AllocationProblem('lock_capacity');
        }

        $recommendation = null;
        if (ProgramRecommendations::indexed($program)) {
            $snapshot = new RecommendationSnapshot($program, $applicationId, $forUpdate);
            [$rows] = ProgramRecommendations::current($program, $snapshot->batch->inputs, $snapshot->batch->pins);
            $row = $rows[$applicationId][$positionId] ?? null;
            if (! $row || $row->eligibility === 'needs_review'
                || ($review && $review->evidence[$applicationId][$positionId]['state'] !== $row->eligibility)) {
                throw new AllocationProblem('recommendations_pending');
            }
            $recommendation = ['score' => (float) $row->score, 'eligibility' => $row->eligibility, 'generation' => $row->generation];
        }
        $version = $review?->lockVersion($applicationId, $positionId);

        $payload = [
            ...($review ? [...$review->batch->contract, 'reviewed_pair' => $review->pairs["$applicationId:$positionId"]] : []),
            'candidate' => CandidateMetadata::allocationPayload($application),
            'position' => $review->batch->inputs['positions'][$positionId] ?? $position->allocationPayload(),
            'weights' => AllocationRun::SCORING_CONFIGURATION['weights'],
        ];

        return [
            'payload' => $payload, 'application' => $application, 'position' => $position,
            'version' => $version, 'prior' => $review ? $program->matching_lock_revision : null, 'failed' => $review->failures[$applicationId][$positionId] ?? [],
            'recommendation' => $recommendation,
            'model' => $application->embedding_model_version,
        ];
    }

    public function unlock(TrainingProgram $program, int $applicationId): void
    {
        DB::transaction(function () use ($program, $applicationId) {
            $program = TrainingProgram::query()->lockForUpdate()->findOrFail($program->id);
            app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);
            $program->applications()->findOrFail($applicationId, ['id']);
            $lock = AllocationLock::where('program_id', $program->id)->where('application_id', $applicationId)->lockForUpdate()->first();
            if ($lock?->review_check) {
                DB::table('training_programs')->where('id', $program->id)->increment('matching_lock_revision');
                app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'delete', 'allocation_lock', $lock->id, $program->id);
            }
            $lock?->delete();
        });
    }
}

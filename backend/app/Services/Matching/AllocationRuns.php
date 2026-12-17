<?php

namespace App\Services\Matching;

use App\Enums\TrainingProgramOperation;
use App\Services\Training\ProgramLifecycleGuard;
use App\Jobs\RunAllocationJob;
use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\TrainingProgram;
use App\Services\MatchingServiceClient;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class AllocationRuns
{
    public function readiness(TrainingProgram $program): array
    {
        $applications = $program->applications()->eligibleForMatching()->withStoredCv()
            ->groupBy('extraction_status')->selectRaw('extraction_status, count(*) as total')
            ->pluck('total', 'extraction_status');
        $positions = $program->positions()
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

            $readiness = $this->readiness($program);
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

            $run = AllocationRun::create([
                'program_id' => $program->id,
                'created_by' => $userId,
                'status' => 'queued',
                'weights_version' => AllocationRun::WEIGHTS_VERSION,
                'scoring_configuration' => AllocationRun::SCORING_CONFIGURATION,
            ]);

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
        [$payload] = $this->lockInputs($program, $applicationId, $positionId);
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

        $threshold = AllocationRun::SCORING_CONFIGURATION['min_match_threshold'];
        $override = $rules !== [] || $score < $threshold;
        if ($override) {
            $token = hash_hmac('sha256', json_encode([$userId, $payload, $rules, $score, $threshold], JSON_THROW_ON_ERROR), config('app.key'));
            if (blank($reason) || ! hash_equals($token, $confirmation ?? '')) {
                throw new AllocationProblem('override_required', 409, [
                    'failed_rules' => $rules, 'score' => $score, 'threshold' => $threshold, 'confirmation' => $token,
                ]);
            }
        }

        return DB::transaction(function () use ($program, $applicationId, $positionId, $userId, $payload, $override, $reason) {
            $program = TrainingProgram::query()->lockForUpdate()->findOrFail($program->id);
            app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);
            [$current, $application, $position] = $this->lockInputs($program, $applicationId, $positionId, true);
            if ($current !== $payload) {
                throw new AllocationProblem('lock_inputs_changed');
            }

            return AllocationLock::updateOrCreate(
                ['program_id' => $program->id, 'application_id' => $applicationId],
                ['position_id' => $positionId, 'locked_by' => $userId, 'override_reason' => $override ? $reason : null],
            )->setRelation('application', $application)->setRelation('position', $position);
        });
    }

    private function lockInputs(TrainingProgram $program, int $applicationId, int $positionId, bool $forUpdate = false): array
    {
        $application = $program->applications()->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($applicationId);
        $position = $program->positions()->when($forUpdate, fn ($query) => $query->lockForUpdate())->findOrFail($positionId);
        if (! $application->isEligibleForMatching() || $application->extraction_status !== 'completed' || blank($application->cv)) {
            throw new AllocationProblem('application_not_ready');
        }
        if ($position->embedding_status !== 'completed') {
            throw new AllocationProblem('position_not_ready');
        }
        if ($application->embedding_model_version !== $position->embedding_model_version) {
            throw new AllocationProblem('embedding_version_mismatch');
        }

        $otherLocks = AllocationLock::query()->where('position_id', $positionId)
            ->where('application_id', '<>', $applicationId)->count();
        if ($otherLocks >= $position->max_seats) {
            throw new AllocationProblem('lock_capacity');
        }

        return [[
            'candidate' => CandidateMetadata::allocationPayload($application),
            'position' => $position->allocationPayload(),
            'weights' => AllocationRun::SCORING_CONFIGURATION['weights'],
        ], $application, $position];
    }

    public function unlock(TrainingProgram $program, int $applicationId): void
    {
        DB::transaction(function () use ($program, $applicationId) {
            $program = TrainingProgram::query()->lockForUpdate()->findOrFail($program->id);
            app(ProgramLifecycleGuard::class)->ensureAllowed($program, TrainingProgramOperation::Recruit);
            $program->applications()->findOrFail($applicationId, ['id']);
            AllocationLock::where('program_id', $program->id)->where('application_id', $applicationId)->delete();
        });
    }
}

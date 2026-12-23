<?php

namespace App\Jobs;

use App\Enums\TrainingProgramOperation;
use App\Models\TrainingProgram;
use App\Services\Training\ProgramLifecycleGuard;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AllocationRun;
use App\Models\User;
use App\Services\Matching\AllocationProblem;
use App\Services\Matching\AllocationSnapshot;
use App\Services\Matching\MatchingServiceException;
use App\Services\Notification\InboxPublisher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RunAllocationJob implements ShouldQueue
{
    use CorrelatesAuditRequests, Queueable;

    public int $timeout;

    public int $tries = 2;

    public int $backoff = 30;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId, private string $locale = 'en')
    {
        $this->captureAuditRequest();
        $this->onConnection('matching')->onQueue('matching');
        $this->timeout = config('services.matching.run_timeout', 1800);
    }

    public function handle(AllocationSnapshot $builder, InboxPublisher $inbox): void
    {
        $run = DB::transaction(function () {
            $programId = AllocationRun::whereKey($this->runId)->value('program_id');
            $program = $programId ? TrainingProgram::sharedLock()->find($programId) : null;
            if (! $program || app(ProgramLifecycleGuard::class)->denial($program, TrainingProgramOperation::Recruit)) {
                $this->markFailed('program_unavailable');

                return null;
            }
            $run = AllocationRun::query()->inProgress()->lockForUpdate()->find($this->runId);
            $run?->update(['status' => 'running']);

            return $run;
        });
        if ($run === null) {
            return;
        }

        try {
            $snapshot = $builder->build($run);
            $this->complete($run->program_id, $snapshot, $inbox);
        } catch (AllocationProblem $error) {
            $this->markFailed($error->reason);
        } catch (MatchingServiceException $error) {
            $status = $error->httpStatus;
            if ($this->attempts() < $this->tries && ($status === null || $status >= 500 || in_array($status, [408, 429], true))) {
                throw $error;
            }
            $this->markFailed('service_unavailable');
        }
    }

    private function complete(int $programId, array $snapshot, InboxPublisher $inbox): void
    {
        DB::transaction(function () use ($programId, $snapshot, $inbox) {
            $program = TrainingProgram::lockForUpdate()->find($programId);
            $run = AllocationRun::query()->inProgress()->lockForUpdate()->find($this->runId);
            if ($run === null) {
                return;
            }

            if (! $program || app(ProgramLifecycleGuard::class)->denial($program, TrainingProgramOperation::Recruit)) {
                $this->markFailed('program_unavailable');

                return;
            }

            if (app(AllocationSnapshot::class)->stale($run, $snapshot['run']['scoring_configuration'])) {
                throw new AllocationProblem('run_stale');
            }
            $run->results()->createMany($snapshot['rows']);
            $run->update([...$snapshot['run'], 'status' => 'completed', 'finished_at' => now()]);

            $recipientId = User::whereKey($run->created_by)->where('status', UserStatus::ACTIVE->value)
                ->whereHas('roles', fn ($query) => $query->where('role', UserRole::TRAINING_TEAM->value))->value('id');
            if ($recipientId !== null) {
                $inbox->publish(
                    null,
                    [$recipientId],
                    'matching_allocation_completed',
                    (string) $run->id,
                    __('matching.notification_title', locale: $this->locale),
                    __('matching.notification_description', locale: $this->locale),
                    ['program_id' => $run->program_id, 'run_id' => $run->id],
                );
            }
        }, 3);
    }

    public function failed(?Throwable $error): void
    {
        $this->markFailed('run_failed');
        Log::warning('Matching allocation job failed.', [
            'run_id' => $this->runId,
            'error_type' => $error ? $error::class : null,
        ]);
    }

    private function markFailed(string $reason): void
    {
        AllocationRun::query()->inProgress()->whereKey($this->runId)->update([
            'status' => 'failed',
            'error' => $reason,
            'finished_at' => now(),
        ]);
    }
}

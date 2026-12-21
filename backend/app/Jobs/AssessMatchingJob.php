<?php

namespace App\Jobs;

use App\Exceptions\ProgramLifecycleConflict;
use App\Services\Matching\AllocationProblem;
use App\Services\Matching\MatchingAssessments;
use App\Services\Matching\MatchingServiceException;
use App\Services\MatchingServiceClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AssessMatchingJob implements ShouldQueue
{
    use CorrelatesAuditRequests, Queueable;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public int $assessmentId)
    {
        $this->captureAuditRequest();
        $this->onConnection('matching')->onQueue('matching');
        $this->timeout = config('services.matching.run_timeout');
    }

    public function handle(MatchingAssessments $reviews, MatchingServiceClient $client): void
    {
        try {
            $reviews->assess($this->assessmentId, $client);
        } catch (AllocationProblem $error) {
            $this->markFailed($error->reason);
        } catch (ProgramLifecycleConflict) {
            $this->markFailed('program_unavailable');
        } catch (MatchingServiceException $error) {
            $this->markFailed(match ($error->httpStatus) {
                404, 422, 503 => 'assessment_unavailable',
                default => 'service_unavailable',
            });
        }
    }

    public function failed(?Throwable $error): void
    {
        $this->markFailed('assessment_failed');
    }

    private function markFailed(string $reason): void
    {
        DB::table('matching_assessments')->where('id', $this->assessmentId)->where('status', 'queued')
            ->update(['status' => 'failed', 'error' => $reason, 'updated_at' => now()]);
    }
}

<?php

namespace App\Jobs;

use App\Services\Matching\Recommendations;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReconcileRecommendationsJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(public int $programId)
    {
        $this->onConnection('matching')->onQueue('matching')->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->programId;
    }

    public function handle(Recommendations $recommendations): void
    {
        $recommendations->reconcile($this->programId);
    }
}

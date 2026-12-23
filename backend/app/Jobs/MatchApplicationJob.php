<?php

namespace App\Jobs;

use App\Services\Matching\Recommendations;
use App\Services\MatchingServiceClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

final class MatchApplicationJob implements ShouldQueue
{
    use CorrelatesAuditRequests, Queueable;

    public int $tries = 3;
    public int $timeout = 210;
    public array $backoff = [30, 120];
    public bool $failOnTimeout = true;
    public string $generation;

    public function __construct(public int $programId, public int $applicationId)
    {
        $this->generation = (string) Str::uuid();
        $this->captureAuditRequest();
        $this->onConnection('matching')->onQueue('matching')->afterCommit();
    }

    public function handle(Recommendations $recommendations, MatchingServiceClient $client): void
    {
        $snapshot = $recommendations->claim($this);
        if (! $snapshot) {
            return;
        }

        $results = $snapshot->results($client->recommend($snapshot->payload()));
        $recommendations->complete($this, $snapshot->fingerprint, $results);
    }

    public function failed(?Throwable $error): void
    {
        app(Recommendations::class)->fail($this);
    }
}

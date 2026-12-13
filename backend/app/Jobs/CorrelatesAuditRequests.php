<?php

namespace App\Jobs;

use App\Services\Audit\AuditRequestContext;
use Illuminate\Support\Str;

trait CorrelatesAuditRequests
{
    private ?string $auditRequestId = null;

    private function captureAuditRequest(): void
    {
        $this->auditRequestId = app(AuditRequestContext::class)->requestId ?? (string) Str::uuid();
    }

    public function middleware(): array
    {
        return [
            function ($job, callable $next) {
                // Jobs queued before deployment already have a stable Laravel payload UUID.
                $requestId = $this->auditRequestId ?? $job->job?->uuid() ?? (string) Str::uuid();

                return app(AuditRequestContext::class)->run($requestId, null, fn () => $next($job));
            },
        ];
    }
}

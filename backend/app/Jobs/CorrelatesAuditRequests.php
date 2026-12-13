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
                $requestId = $this->auditRequestId ?? (string) Str::uuid();

                return app(AuditRequestContext::class)->run($requestId, null, fn () => $next($job));
            },
        ];
    }
}

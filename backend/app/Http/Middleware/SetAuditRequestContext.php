<?php

namespace App\Http\Middleware;

use App\Services\Audit\AuditRequestContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class SetAuditRequestContext
{
    public function __construct(private AuditRequestContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = (string) Str::uuid();
        // Trust only the socket peer until production proxy addresses and headers are verified.
        $sourceIp = filter_var($request->server->get('REMOTE_ADDR'), FILTER_VALIDATE_IP) ?: null;

        return $this->context->run($requestId, $sourceIp, function () use ($request, $next, $requestId) {
            $response = $next($request);
            $response->headers->set('X-Request-ID', $requestId);

            return $response;
        });
    }
}

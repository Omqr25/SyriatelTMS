<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

final class CheckApiRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        // Count malformed and unauthenticated traffic before reserving nonce storage.
        return app(ThrottleRequests::class)->handle($request, function (Request $request) use ($next) {
            // Native image, form and download navigations cannot attach custom headers.
            if ($request->routeIs('gallery.image', 'applicant-exports.ticket', 'applicant-exports.download')) {
                return $next($request);
            }

            $time = $request->header('X-Request-Timestamp', '');
            $nonce = $request->header('X-Request-Nonce', '');
            $now = now()->timestamp;
            $skew = config('api_security.skew_seconds');
            $mutating = ! $request->isMethodSafe() || $request->routeIs(
                'auth.logout', 'applications.activate', 'applications.assign',
                'applications.decision', 'applications.trainer-decision'
            );
            if (! preg_match('/^[0-9]{10}$/D', $time) || abs($now - (int) $time) > $skew
                || ($mutating && ! preg_match('/^[a-f0-9]{32}$/D', $nonce))) {
                return response()->json(['message' => 'Invalid request timestamp or nonce.', 'reason' => 'invalid_freshness'], 422);
            }

            // A future timestamp stays valid until its own deadline, including the last second.
            if ($mutating && ! Cache::add('api-nonce:'.$nonce, 1, (int) $time + $skew - $now + 1)) {
                return response()->json(['message' => 'Request already received.', 'reason' => 'replayed_request'], 409);
            }

            return $next($request);
        }, 'api-source');
    }
}

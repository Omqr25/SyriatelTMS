<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireSecureTransport
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local', 'development', 'testing') && ! $request->isSecure()) {
            abort(403, 'HTTPS required.');
        }

        return $next($request);
    }
}

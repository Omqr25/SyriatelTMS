<?php

namespace App\Http\Middleware;

use App\Services\Training\GuestApplicationSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireApplicationSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') || $request->query('include') === 'application_form') {
            GuestApplicationSession::check($request->header('X-Application-Session'));

            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        return $next($request);
    }
}

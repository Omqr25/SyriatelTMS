<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Exceptions\TrainingProgramEnded;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiSessionIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');
        if (! $user) {
            throw new AuthenticationException(guards: ['api']);
        }

        if ($user->hasCompletedTraining()) {
            throw new TrainingProgramEnded;
        }

        if ($user->status !== UserStatus::ACTIVE) {
            throw new AuthenticationException(guards: ['api']);
        }

        // Tokens issued before this claim was introduced belong to version zero.
        $guard = Auth::guard('api');
        $version = $guard->getToken() ? $guard->payload()->get('session_version') : null;
        if (($version ?? 0) !== (int) $user->session_version) {
            throw new AuthenticationException(guards: ['api']);
        }

        if ($user->must_change_password && ! $request->routeIs('auth.change-password', 'auth.logout')) {
            throw new ErrorException(__('auth.passwordChangeRequired'), 403, ['reason' => 'password_change_required']);
        }

        return $next($request);
    }
}

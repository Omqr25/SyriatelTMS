<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Exceptions\TrainingProgramEnded;
use App\Services\Auth\AccountLifecycle;
use Closure;
use Illuminate\Support\Facades\Cache;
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

        $request->attributes->set('audit.actor', $user);
        $guard = Auth::guard('api');
        $payload = $guard->getToken() ? $guard->payload() : null;
        $surveyOnly = $payload?->get('survey_only') === true;
        $completed = $user->hasCompletedTraining();
        if ($user->locked_until?->isFuture() || $user->dormant_at || (! $completed && AccountLifecycle::overdue($user))) {
            throw new AuthenticationException(guards: ['api']);
        }
        if (($surveyOnly || $completed)
            && ! ($surveyOnly && $request->routeIs('trainee.surveys.*', 'auth.logout', 'auth.activity'))) {
            throw new TrainingProgramEnded;
        }

        if ($user->status !== UserStatus::ACTIVE
            && ! ($surveyOnly && $completed && $user->status === UserStatus::INACTIVE
                && $user->training_completion_program_id !== null)) {
            throw new AuthenticationException(guards: ['api']);
        }

        // Tokens issued before this claim was introduced belong to version zero.
        $version = $payload?->get('session_version');
        if (($version ?? 0) !== (int) $user->session_version) {
            throw new AuthenticationException(guards: ['api']);
        }

        if ($user->must_change_password && ! $request->routeIs('auth.change-password', 'auth.logout', 'auth.activity')) {
            $request->attributes->set('audit.denial', true);
            throw new ErrorException(__('auth.passwordChangeRequired'), 403, ['reason' => 'password_change_required']);
        }

        if ($payload && ! $request->routeIs('auth.logout')) {
            // Only explicit activity extends a session. Polls never move the deadline.
            $key = 'api-activity:'.$payload->get('jti');
            $lifetime = (int) config('session.lifetime') * 60;
            $last = Cache::get($key, $payload->get('iat'));
            $now = now()->timestamp;
            if ($now - $last >= $lifetime) {
                throw new AuthenticationException(guards: ['api']);
            }
            if ($request->routeIs('auth.activity')) {
                Cache::put($key, $now, $lifetime);
                if (! $surveyOnly) {
                    $user->newQuery()->whereKey($user->id)->where('session_version', $user->session_version)
                        ->where('status', UserStatus::ACTIVE)->toBase()->update(['last_activity_at' => now()]);
                }
            }
        }

        return $next($request);
    }
}

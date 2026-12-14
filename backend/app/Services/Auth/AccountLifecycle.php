<?php

namespace App\Services\Auth;

use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Audit\SecurityAudit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

final class AccountLifecycle
{
    // The caller holds the user row lock and saves the account in the same transaction.
    public static function revoke(User $user): void
    {
        if ($user->isDirty('email')) {
            Password::deleteToken($user->fresh());
        }
        Password::deleteToken($user);
        $user->deviceTokens()->delete();
        $user->session_version++;
        $user->remember_token = null;
    }

    public static function clearFailures(User $user): void
    {
        $user->login_failures = null;
        $user->locked_until = null;
    }

    public static function rememberPassword(User $user): void
    {
        if ($user->password !== null) {
            $user->password_history = array_slice(
                [$user->password, ...($user->password_history ?? [])], 0, config('auth.accounts.history')
            );
        }
    }

    // Public throttling depends only on this client's denied requests, never on account state.
    public static function retryAfter(string $email, string $ip, bool $accepted): int
    {
        $key = 'login-denials:'.hash('sha256', $ip.'|'.mb_strtolower($email));
        return Cache::lock($key.':lock', 5)->block(3, function () use ($key, $accepted) {
            if ($accepted) {
                Cache::forget($key);
                return 0;
            }
            $now = now()->timestamp;
            $state = Cache::get($key, []);
            if (($state['until'] ?? 0) > $now) {
                return $state['until'] - $now;
            }
            $window = config('auth.accounts.window_minutes') * 60;
            $times = array_values(array_filter($state['times'] ?? [], fn ($t) => $t > $now - $window));
            $times[] = $now;
            if (count($times) >= config('auth.accounts.login_attempts')) {
                $seconds = config('auth.accounts.lock_minutes') * 60;
                Cache::put($key, ['until' => $now + $seconds], $seconds);
            } else {
                Cache::put($key, ['times' => $times], $window);
            }
            return 0;
        });
    }

    public static function failedLogin(User $user): void
    {
        $cutoff = now()->subMinutes(config('auth.accounts.window_minutes'))->timestamp;
        $failures = array_values(array_filter($user->login_failures ?? [], fn ($time) => $time > $cutoff));
        $failures[] = now()->timestamp;
        $user->login_failures = $failures;
        if (count($failures) >= config('auth.accounts.login_attempts')) {
            $user->locked_until = now()->addMinutes(config('auth.accounts.lock_minutes'));
            $user->session_version++;
            $user->deviceTokens()->delete();
            app(SecurityAudit::class)->account('account_locked', $user, 'denied');
        }
        $user->saveOrFail();
    }

    public static function overdue(User $user): bool
    {
        return config('auth.accounts.disable_dormant') && $user->status === UserStatus::ACTIVE
            && ($user->restored_at ?? $user->last_login_at ?? $user->created_at)?->lte(now()->subDays(config('auth.accounts.idle_days')));
    }

    public static function disableDormant(): int
    {
        if (! config('auth.accounts.disable_dormant')) {
            return 0;
        }
        $count = 0;
        $cutoff = now()->subDays(config('auth.accounts.idle_days'));
        $ids = User::where('status', UserStatus::ACTIVE)
            ->whereRaw('COALESCE(restored_at, last_login_at, created_at) <= ?', [$cutoff])
            ->select('id')->lazyById();
        foreach ($ids as $candidate) {
            $count += DB::transaction(function () use ($candidate) {
                $user = User::lockForUpdate()->find($candidate->id);
                if (! $user || ! self::overdue($user) || $user->hasCompletedTraining()) {
                    return 0;
                }
                self::revoke($user);
                $user->status = UserStatus::INACTIVE;
                $user->dormant_at = now();
                $user->saveOrFail();
                app(SecurityAudit::class)->account('account_dormant', $user);
                return 1;
            }, 3);
        }
        return $count;
    }

    public static function restore(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $user = User::where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNotNull('dormant_at')->where('status', UserStatus::INACTIVE))
                ->orWhere(fn ($q) => $q->where('status', UserStatus::ACTIVE)->where('locked_until', '>', now())))
                ->lockForUpdate()->find($id);
            if (! $user || $user->hasCompletedTraining() || $user->training_completion_program_id !== null) {
                return false;
            }
            self::revoke($user);
            self::clearFailures($user);
            $user->status = UserStatus::ACTIVE;
            $user->dormant_at = null;
            // Allow recovery without inventing a login. The next successful login clears this grace period.
            $user->restored_at = now();
            self::rememberPassword($user);
            $user->password = null;
            $user->must_change_password = true;
            $user->saveOrFail();
            app(SecurityAudit::class)->account('account_restored', $user);
            return true;
        }, 3);
    }
}

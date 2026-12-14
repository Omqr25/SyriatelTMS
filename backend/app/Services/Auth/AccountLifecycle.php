<?php

namespace App\Services\Auth;

use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Audit\SecurityAudit;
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

    public static function failedLogin(User $user): void
    {
        $cutoff = now()->subMinutes(config('accounts.window_minutes'))->timestamp;
        $failures = array_values(array_filter($user->login_failures ?? [], fn ($time) => $time > $cutoff));
        $failures[] = now()->timestamp;
        $user->login_failures = $failures;
        if (count($failures) >= config('accounts.login_attempts')) {
            $user->locked_until = now()->addMinutes(config('accounts.lock_minutes'));
            $user->session_version++;
            $user->deviceTokens()->delete();
            app(SecurityAudit::class)->account('account_locked', $user, 'denied');
        }
        $user->saveOrFail();
    }

    public static function overdue(User $user): bool
    {
        return config('accounts.disable_dormant') && $user->status === UserStatus::ACTIVE
            && ($user->last_activity_at ?? $user->created_at)?->lte(now()->subDays(config('accounts.idle_days')));
    }

    public static function disableDormant(): int
    {
        if (! config('accounts.disable_dormant')) {
            return 0;
        }
        $count = 0;
        $cutoff = now()->subDays(config('accounts.idle_days'));
        $ids = User::where('status', UserStatus::ACTIVE)
            ->where(fn ($q) => $q->where('last_activity_at', '<=', $cutoff)
                ->orWhere(fn ($q) => $q->whereNull('last_activity_at')->where('created_at', '<=', $cutoff)))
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
            $user = User::whereNotNull('dormant_at')->where('status', UserStatus::INACTIVE)->lockForUpdate()->find($id);
            if (! $user || $user->hasCompletedTraining() || $user->training_completion_program_id !== null) {
                return false;
            }
            self::revoke($user);
            self::clearFailures($user);
            $user->status = UserStatus::ACTIVE;
            $user->dormant_at = null;
            $user->last_activity_at = now();
            $user->password = null;
            $user->must_change_password = true;
            $user->saveOrFail();
            app(SecurityAudit::class)->account('account_restored', $user);
            return true;
        }, 3);
    }
}

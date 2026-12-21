<?php

namespace App\Services\Auth;

use App\Enums\SurveyParticipationStatus;
use App\Enums\SurveyStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Exceptions\TrainingProgramEnded;
use App\Helpers\ApiCode;
use App\Http\Requests\Auth\LoginRequest;
use App\Mail\AccountCreatedMail;
use App\Models\User;
use App\Services\Audit\SecurityAudit;
use App\Policies\SurveyPolicy;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use RuntimeException;
use Throwable;

class AuthService
{
    public function login(LoginRequest $request): ?array
    {

        // Commit failed attempts before returning the same rejection to every caller.
        $result = DB::transaction(function () use ($request) {
            $user = User::where('email', $request->email)->lockForUpdate()->first();
            if ($user?->password === null) {
                Hash::make($request->password);
                return null;
            }
            $valid = Hash::check($request->password, $user->password);
            if ($user->locked_until?->isFuture() || $user->dormant_at) {
                return null;
            }
            if (! $valid) {
                if ($user->status === UserStatus::ACTIVE || $user->training_completion_program_id !== null) {
                    AccountLifecycle::failedLogin($user);
                }
                return null;
            }

            $surveyOnly = $user->hasCompletedTraining();
            if ($surveyOnly ? ! $this->canAccessExitSurvey($user)
                : ($user->status !== UserStatus::ACTIVE || AccountLifecycle::overdue($user))) {
                return null;
            }
            AccountLifecycle::clearFailures($user);
            $user->last_login_at = now();
            $user->restored_at = null;
            $user->last_activity_at = now();
            $user->saveOrFail();
            return [$user, $surveyOnly];
        }, 3);
        $retry = AccountLifecycle::retryAfter($request->email, $request->ip(), (bool) $result);
        if (! $result) {
            app(SecurityAudit::class)->account('login', null, 'failure');
            if ($retry) {
                throw new ThrottleRequestsException(__('auth.failed'), null, ['Retry-After' => $retry]);
            }
            throw new ErrorException(__('auth.failed', locale: $request->getPreferredLanguage(['en', 'ar'])), ApiCode::UNAUTHORIZED);
        }
        [$user, $surveyOnly] = $result;

        $roles = $user->roles()
            ->pluck('role')
            ->toArray();

        $token = JWTAuth::claims([
            'roles' => $roles,
            ...($surveyOnly ? ['survey_only' => true] : []),
        ])->fromUser($user);

        app(SecurityAudit::class)->account('login', $user, role: count($roles) === 1 ? $roles[0] : null);

        return [
            'token' => $token,
            'user' => $user,
        ];
    }
    private function canAccessExitSurvey(User $user): bool
    {
        return ! $user->must_change_password
            && $user->roles()->where('role', UserRole::TRAINEE->value)->exists()
            && app(SurveyPolicy::class)->visibleSurveys($user)
                ->where('include_completed_trainees', true)
                ->where('status', SurveyStatus::OPEN)
                ->where('opens_at', '<=', now())
                ->where('closes_at', '>', now())
                ->whereHas('recipients', fn ($query) => $query
                    ->where('user_id', $user->id)
                    ->whereNull('excluded_at')
                    ->whereIn('participation_status', [SurveyParticipationStatus::PENDING, SurveyParticipationStatus::DRAFT]))
                ->exists();
    }

    public function logout(){
        $user = auth('api')->user();
        JWTAuth::invalidate(JWTAuth::getToken());
        app(SecurityAudit::class)->account('logout', $user);
    }

    public function changePassword(array $data): void
    {
        $authenticated = auth('api')->user();
        DB::transaction(function () use ($authenticated, $data) {
            $user = User::lockForUpdate()->find($authenticated->id);
            if (! $user || $user->status !== UserStatus::ACTIVE || (int) $user->session_version !== (int) $authenticated->session_version) {
                throw new AuthenticationException(guards: ['api']);
            }
            if ($user->hasCompletedTraining()) {
                throw new TrainingProgramEnded;
            }
            if ($user->password === null || ! Hash::check($data['current_password'], $user->password)) {
                throw new ErrorException(__('auth.password'), ApiCode::BAD_REQUEST);
            }

            $this->replacePasswordAndRevokeSessions($user, $data['new_password'], 'new_password');
            Password::deleteToken($user);
            app(SecurityAudit::class)->account('password_change', $user);
        }, 3);
    }

    private function replacePasswordAndRevokeSessions(User $user, string $password, string $field = 'password'): void
    {
        foreach ([$user->password, ...($user->password_history ?? [])] as $hash) {
            if ($hash !== null && Hash::check($password, $hash)) {
                throw \Illuminate\Validation\ValidationException::withMessages([$field => __('auth.reused')]);
            }
        }
        AccountLifecycle::rememberPassword($user);
        AccountLifecycle::clearFailures($user);
        $user->last_activity_at = now();
        $user->password = $password;
        $user->session_version++;
        $user->must_change_password = false;
        if (! $user->save()) {
            throw new RuntimeException('Password update was cancelled.');
        }
        $user->deviceTokens()->delete();
    }

    public function sendResetPasswordLink(string $email, ?int $activationUserId = null): void
    {
        PasswordLink::ensureDeliveryConfigured();
        DB::transaction(function () use ($email, $activationUserId) {
            $account = $this->lockActiveRecoveryAccount($email);
            if (! $account || ($activationUserId !== null
                && ($account->id !== $activationUserId || ! $account->must_change_password))) {
                return;
            }

            // Activation and recovery share a single expiring token per account.
            Password::sendResetLink([
                'email' => $account->email,
                'status' => UserStatus::ACTIVE->value,
            ], static function (User $user, string $token) use ($activationUserId): void {
                app(SecurityAudit::class)->account($activationUserId === null ? 'password_recovery' : 'activation_link', $user);
                DB::afterCommit(static function () use ($user, $token, $activationUserId): void {
                    try {
                        if ($activationUserId !== null) {
                            Mail::to($user->email)->send(
                                new AccountCreatedMail($user->name, PasswordLink::url($user, $token, true))
                            );
                        } else {
                            $user->sendPasswordResetNotification($token);
                        }
                    } catch (Throwable $exception) {
                        // Drop only the undelivered token so retries are not skipped by the broker throttle.
                        try {
                            DB::transaction(static function () use ($user, $token): void {
                                $locked = User::lockForUpdate()->find($user->id);
                                if ($locked && Password::tokenExists($locked, $token)) {
                                    Password::deleteToken($locked);
                                }
                            }, 3);
                        } catch (Throwable) {
                            // Keep the original delivery exception.
                        }
                        throw $exception;
                    }
                    event(new PasswordResetLinkSent($user));
                });
            });
        }, 3);
    }

    public function resetPassword(array $data): array
    {
        return DB::transaction(function () use ($data) {
            // Hold the same lock as a signed-in password change before validating the reset token.
            $user = $this->lockActiveRecoveryAccount($data['email']);
            $activation = $user?->password === null;
            $digest = hash('sha256', $data['token']);
            // Run the broker's timebox even for ineligible users. A null primary key cannot match.
            $status = Password::reset(
                ['id' => $user?->id, 'status' => UserStatus::ACTIVE->value] + $data,
                function (User $account, string $password) use ($digest) {
                    if ($account->password === null) {
                        // Keep only a non-redeemable receipt for the first password setup.
                        $account->consumed_activation_digest = $digest;
                    }
                    $this->replacePasswordAndRevokeSessions($account, $password);
                },
            );

            if ($status !== Password::PASSWORD_RESET) {
                $replayed = hash_equals((string) $user?->consumed_activation_digest, $digest);
                throw new ErrorException(__('passwords.token'), $replayed ? 410 : 422);
            }

            app(SecurityAudit::class)->account($activation ? 'account_activation' : 'password_reset', $user);

            return ['user_id' => $user->id, 'session_version' => (int) $user->refresh()->session_version];
        }, 3);
    }

    private function lockActiveRecoveryAccount(string $email): ?User
    {
        $user = User::where('email', $email)->where('status', UserStatus::ACTIVE->value)->lockForUpdate()->first();

        return $user && ! $user->hasCompletedTraining() && ! AccountLifecycle::overdue($user) ? $user : null;
    }

}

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
use App\Models\User;
use App\Policies\SurveyPolicy;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use RuntimeException;

class AuthService
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function login(LoginRequest $request): ?array
    {

        $user = User::where('email', $request->email)->first();
//        dd([
//            'email' => $user?->email,
//            'password_hash' => $user?->password,
//            'matches' => Hash::check($request->password, $user?->password),
//        ]);

        if (!$user) {
            throw new ErrorException(__('auth.userNotFound'),ApiCode::NOT_FOUND);
        }

        if (!Hash::check($request->password, $user->password)) {
            throw new ErrorException(__('auth.password'),ApiCode::UNAUTHORIZED);
        }

        $surveyOnly = $user->hasCompletedTraining();
        if ($surveyOnly && ! $this->canAccessExitSurvey($user)) {
            throw new TrainingProgramEnded;
        }

        if (! $surveyOnly && $user->status !== UserStatus::ACTIVE) {
            throw new ErrorException(__('auth.userNotActive'),ApiCode::UNAUTHORIZED);
        }

        $roles = $user->roles()
            ->pluck('role')
            ->toArray();

        $token = JWTAuth::claims([
            'roles' => $roles,
            ...($surveyOnly ? ['survey_only' => true] : []),
        ])->fromUser($user);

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
        JWTAuth::invalidate(JWTAuth::getToken());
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
            if (! Hash::check($data['current_password'], $user->password)) {
                throw new ErrorException(__('auth.password'), ApiCode::BAD_REQUEST);
            }

            $this->replacePasswordAndRevokeSessions($user, $data['new_password']);
            Password::deleteToken($user);
        }, 3);
    }

    private function replacePasswordAndRevokeSessions(User $user, string $password): void
    {
        $user->password = $password;
        $user->session_version++;
        $user->must_change_password = false;
        if (! $user->save()) {
            throw new RuntimeException('Password update was cancelled.');
        }
        $user->deviceTokens()->delete();
    }

    public function sendResetPasswordLink(string $email): void
    {
        $status = DB::transaction(function () use ($email) {
            // Serialize reset-token issuance with password changes and resets for this account.
            if (! $this->lockActiveRecoveryAccount($email)) {
                return Password::INVALID_USER;
            }

            return Password::sendResetLink([
                'email' => $email,
                'status' => UserStatus::ACTIVE->value,
            ], static function (User $user, string $token): void {
                DB::afterCommit(static function () use ($user, $token): void {
                    $user->sendPasswordResetNotification($token);
                    event(new PasswordResetLinkSent($user));
                });
            });
        }, 3);

        if ($status !== Password::RESET_LINK_SENT)
        {
            throw new ErrorException(__($status), ApiCode::BAD_REQUEST);
        }
    }

    public function resetPassword(array $data): array
    {
        return DB::transaction(function () use ($data) {
            // Hold the same lock as a signed-in password change before validating the reset token.
            $user = $this->lockActiveRecoveryAccount($data['email']);
            if (! $user) {
                throw new ErrorException(__(Password::INVALID_USER), ApiCode::BAD_REQUEST);
            }

            $status = Password::reset(
                $data + ['status' => UserStatus::ACTIVE->value],
                fn (User $account, string $password) => $this->replacePasswordAndRevokeSessions($user, $password),
            );

            if ($status !== Password::PASSWORD_RESET) {
                throw new ErrorException(__($status), ApiCode::BAD_REQUEST);
            }

            return ['user_id' => $user->id, 'session_version' => (int) $user->session_version];
        }, 3);
    }

    private function lockActiveRecoveryAccount(string $email): ?User
    {
        $user = User::where('email', $email)->where('status', UserStatus::ACTIVE->value)->lockForUpdate()->first();

        return $user?->hasCompletedTraining() ? null : $user;
    }

}

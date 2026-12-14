<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'status',
        'phone_number',
        'must_change_password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'last_login_at', 'restored_at', 'password_history', 'last_activity_at', 'dormant_at', 'login_failures', 'locked_until',
        'consumed_activation_digest',
        'training_program_admin',
        'session_version',
        'training_completion_program_id',
        'must_change_password',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'restored_at' => 'datetime',
            'password_history' => 'encrypted:array',
            'last_activity_at' => 'datetime',
            'dormant_at' => 'datetime',
            'login_failures' => 'array',
            'locked_until' => 'datetime',
            'email_verified_at' => 'datetime',
            'training_program_admin' => 'boolean',
            'session_version' => 'integer',
            'must_change_password' => 'boolean',
            'password' => 'hashed',
            'status'=>UserStatus::class,
        ];
    }


    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims(): array
    {
        return [
            'idle_seconds' => (int) config('session.lifetime') * 60,
            'session_version' => (int) $this->session_version,
            'must_change_password' => (bool) $this->must_change_password,
        ];
    }

    public function trainer()
    {
        return $this->hasOne(Trainer::class)->where('current_profile', true);
    }

    public function trainee()
    {
        return $this->hasOne(Trainee::class , 'user_id' , 'id');
    }

    public function hasCompletedTraining(): bool
    {
        if ($this->status === UserStatus::FIRED) {
            return false;
        }

        $trainee = $this->trainee()->with('application.trainingProgram')->first();
        $application = $trainee?->application;
        $program = $application?->trainingProgram;

        return $program !== null
            && $trainee->status !== TraineeStatus::FIRED
            && $application->status !== ApplicationStatus::FIRED
            && ($program->hasEnded() || $trainee->status === TraineeStatus::COMPLETED || $application->status === ApplicationStatus::COMPLETED)
            && ! $this->roles()->whereIn('role', [UserRole::TRAINING_TEAM, UserRole::TRAINER])->exists();
    }

    public function publishedAnnouncements()
    {
        return $this->hasMany(Announcement::class, 'publisher_id');
    }

    public function announcementAudiences()
    {
        return $this->hasMany(AnnouncementAudience::class, 'audience_id');
    }

    public function sentNotifications()
    {
        return $this->hasMany(Notification::class, 'notifier_id');
    }

    public function notified()
    {
        return $this->hasMany(Notified::class, 'notified_id');
    }

    public function userRoles(): HasMany
    {
        return $this->hasMany(\App\Models\UserRole::class, 'user_id');
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class,'user_roles')->withPivot('assigned_at');
    }



    public function traineeFiresMade(): HasMany
    {
        return $this->hasMany(FiredTrainee::class, 'fired_bY');
    }

    public function deviceTokens()
    {
        return $this->hasMany(DeviceToken::class);
    }

    public function routeNotificationForFcm(): array
    {
        return $this->deviceTokens()
            ->pluck('token')
            ->all();
    }

}

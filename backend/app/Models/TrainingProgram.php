<?php

namespace App\Models;

use App\Enums\TrainingProgramPhase;
use App\Enums\TrainingProgramStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TrainingProgram extends Model
{
    use HasFactory;

    public const TIMEZONE = 'Asia/Damascus';

    protected $attributes = ['registration_has_opened' => false, 'revision' => 1];

    protected $hidden = ['matching_lock_revision'];

    protected $fillable = [
        'name',
        'description',
        'application_start_date',
        'application_end_date',
        'start_date',
        'end_date',
    ];

    protected function casts(): array
    {
        return [
            'application_start_date' => 'date',
            'application_end_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'status' => TrainingProgramStatus::class,
            'registration_has_opened' => 'boolean',
            'revision' => 'integer',
            'archived_at' => 'datetime',
            'drafted_at' => 'datetime',
            'completed_on' => 'immutable_date',
        ];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function enrollments(): HasManyThrough
    {
        return $this->hasManyThrough(Trainee::class, Application::class);
    }

    public function completedEnrollments(): HasManyThrough
    {
        return $this->enrollments()->where('trainees.status', \App\Enums\TraineeStatus::COMPLETED);
    }

    public function applicationForm(): HasOne
    {
        return $this->hasOne(ApplicationForm::class);
    }

    public function publishedApplicationForm(): HasOne
    {
        return $this->applicationForm()->whereNotNull('published_at');
    }

    public function programs(): HasMany
    {
        return $this->hasMany(Program::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }

    public function completionAt(): CarbonImmutable
    {
        return $this->completed_on !== null
            ? CarbonImmutable::parse($this->completed_on->toDateString(), self::TIMEZONE)
            : CarbonImmutable::parse($this->end_date->toDateString(), self::TIMEZONE)->addDay();
    }

    public function hasEnded(): bool
    {
        return ! $this->isDraft() && ($this->completed_on !== null || now(self::TIMEZONE)->gte($this->completionAt()));
    }

    public function isDraft(): bool
    {
        return $this->drafted_at !== null;
    }

    public function isVisible(): bool
    {
        return ! $this->isDraft() && $this->archived_at === null;
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('drafted_at')->whereNull('archived_at');
    }

    public function scopeOperational(Builder $query, ?string $date = null): Builder
    {
        return $query->visible()
            ->whereNull('completed_on')
            ->where('end_date', '>=', $date ?? today(self::TIMEZONE)->toDateString());
    }

    public function scopeInProgress(Builder $query): Builder
    {
        $today = today(self::TIMEZONE)->toDateString();

        return $query->operational($today)->whereDate('start_date', '<=', $today);
    }

    public function lifecyclePhase(): TrainingProgramPhase
    {
        $today = today(self::TIMEZONE)->toDateString();

        return match (true) {
            $this->hasEnded() => TrainingProgramPhase::Completed,
            $this->isDraft() => TrainingProgramPhase::Upcoming,
            $today >= $this->start_date->toDateString() => TrainingProgramPhase::InProgress,
            $today < $this->application_start_date->toDateString() => TrainingProgramPhase::Upcoming,
            $today <= $this->application_end_date->toDateString() => TrainingProgramPhase::RegistrationOpen,
            default => TrainingProgramPhase::RegistrationClosed,
        };
    }

    public function phase(): string
    {
        // Existing clients group drafts and administrative archives together.
        return $this->isVisible() ? $this->lifecyclePhase()->value : 'archived';
    }

    public function registrationStatus(): TrainingProgramStatus
    {
        return $this->isVisible() && $this->lifecyclePhase() === TrainingProgramPhase::RegistrationOpen
            ? TrainingProgramStatus::OPEN : TrainingProgramStatus::CLOSED;
    }

    // Call on a model loaded with the relationship existence flags.
    public function deletionBlock(): ?string
    {
        if (! $this->isVisible()) {
            return 'archived';
        }
        if ($this->registration_has_opened || today()->gte($this->application_start_date) || $this->status === TrainingProgramStatus::OPEN) {
            return 'opened';
        }
        if ($this->applications_exists || $this->programs_exists || $this->certificates_exists) {
            return 'linked';
        }

        if ($this->published_application_form_exists) {
            return 'published_form';
        }

        return $this->registration_has_opened === null ? 'unknown_history' : null;
    }

    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }
}

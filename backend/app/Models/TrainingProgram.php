<?php

namespace App\Models;

use App\Enums\TrainingProgramStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TrainingProgram extends Model
{
    use HasFactory;

    public const TIMEZONE = 'Asia/Damascus';

    protected $attributes = ['registration_has_opened' => false, 'revision' => 1];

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
        ];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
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
        return CarbonImmutable::parse($this->end_date->toDateString(), self::TIMEZONE)->addDay()->startOfDay();
    }

    public function hasEnded(): bool
    {
        return now(self::TIMEZONE)->gte($this->completionAt());
    }

    public function phase(): string
    {
        $today = today();

        return match (true) {
            $this->archived_at !== null => 'archived',
            $today->lt($this->application_start_date) => 'upcoming',
            $today->lte($this->application_end_date) => 'registration_open',
            $today->lt($this->start_date) => 'registration_closed',
            $today->lte($this->end_date) => 'in_progress',
            default => 'completed',
        };
    }

    public function registrationStatus(): TrainingProgramStatus
    {
        return $this->phase() === 'registration_open' ? TrainingProgramStatus::OPEN : TrainingProgramStatus::CLOSED;
    }

    // Call on a model loaded with the relationship existence flags.
    public function deletionBlock(): ?string
    {
        if ($this->archived_at) {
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

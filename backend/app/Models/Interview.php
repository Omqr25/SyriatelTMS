<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Interview extends Model
{
    use HasFactory;

    public const MIN_DURATION_MINUTES = 15;
    public const DEFAULT_DURATION_MINUTES = 60;
    public const MAX_DURATION_MINUTES = 180;

    protected $fillable = [
        'application_id',
        'trainer_id',
        'time',
        'duration_minutes',
        'end_time',
        'schedule_version',
        'cancelled_at',
        'location',
        'evaluation',
        'interview_note',
        'evaluation_feedback',
    ];

    protected function casts(): array
    {
        return [
            'time' => 'datetime',
            'duration_minutes' => 'integer',
            'end_time' => 'datetime',
            'cancelled_at' => 'datetime',
            'evaluation' => 'decimal:2',
            'evaluation_feedback' => 'array',
        ];
    }

    public function durationMinutes(): int
    {
        return $this->duration_minutes ?? self::DEFAULT_DURATION_MINUTES;
    }

    public function scheduleVersion(): int
    {
        return (int) $this->schedule_version;
    }

    public function evaluationContext(): array
    {
        return [
            'interviewer_name' => $this->trainer?->user?->name,
            'department' => $this->trainer?->department?->name,
            'applicant_name' => $this->application->full_name,
            'specialization' => $this->application->academic_major,
            'university' => $this->application->university,
            'interview_date' => $this->time->toDateString(),
        ];
    }

    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class);
    }
}

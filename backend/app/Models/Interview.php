<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Interview extends Model
{
    use HasFactory;

    protected $fillable = [
        'application_id',
        'trainer_id',
        'time',
        'location',
        'evaluation',
        'interview_note',
        'evaluation_feedback',
    ];

    protected function casts(): array
    {
        return [
            'time' => 'datetime',
            'evaluation' => 'decimal:2',
            'evaluation_feedback' => 'array',
        ];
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

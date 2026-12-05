<?php

namespace App\Models;

use App\Enums\SurveyParticipationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SurveyRecipient extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['participation_status' => 'pending', 'reminder_count' => 0];

    protected function casts(): array
    {
        return [
            'participation_status' => SurveyParticipationStatus::class,
            'enrolled_at' => 'immutable_datetime',
            'draft_started_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'excluded_at' => 'immutable_datetime',
            'last_reminded_at' => 'immutable_datetime',
            'reminder_count' => 'integer',
        ];
    }

    public function reminderLogs(): HasMany
    {
        return $this->hasMany(SurveyReminderLog::class);
    }

    public function trainee(): BelongsTo
    {
        return $this->belongsTo(Trainee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

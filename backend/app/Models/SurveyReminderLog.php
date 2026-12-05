<?php

namespace App\Models;

use App\Enums\SurveyReminderType;
use Illuminate\Database\Eloquent\Model;

class SurveyReminderLog extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'reminder_type' => SurveyReminderType::class,
            'sent_at' => 'immutable_datetime',
        ];
    }
}

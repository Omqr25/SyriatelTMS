<?php

namespace App\Models;

use App\Exceptions\ProgramLifecycleConflict;
use App\Services\Training\ProgramLifecycleGuard;
use App\Enums\SurveyStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Survey extends Model
{
    protected $guarded = ['id'];

    protected $attributes = [
        'status' => 'draft',
        'revision' => 1,
        'is_anonymous' => false,
        'include_completed_trainees' => false,
        'include_late_joiners' => false,
        'duration_value' => 24,
        'duration_unit' => 'h',
    ];

    protected function casts(): array
    {
        return [
            'status' => SurveyStatus::class,
            'training_program_id' => 'integer',
            'revision' => 'integer',
            'is_anonymous' => 'boolean',
            'include_completed_trainees' => 'boolean',
            'include_late_joiners' => 'boolean',
            'duration_value' => 'integer',
            'opens_at' => 'immutable_datetime',
            'closes_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'closed_early_at' => 'immutable_datetime',
            'closing_reminder_sent_at' => 'immutable_datetime',
        ];
    }

    public static function lockForLifecycle(int $id): self
    {
        $programId = self::whereKey($id)->value('training_program_id');
        abort_unless($programId !== null, 404);
        $program = app(ProgramLifecycleGuard::class)->lock($programId);
        $survey = self::lockForUpdate()->findOrFail($id);
        if ((int) $survey->training_program_id !== (int) $program->id) {
            throw new ProgramLifecycleConflict('PROGRAM_CONTEXT_MISMATCH');
        }

        return $survey->setRelation('trainingProgram', $program);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function trainingProgram(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(SurveyQuestion::class)->orderBy('display_order')->orderBy('id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(SurveyRecipient::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class);
    }

    public function announcement(): HasOne
    {
        return $this->hasOne(Announcement::class);
    }
}

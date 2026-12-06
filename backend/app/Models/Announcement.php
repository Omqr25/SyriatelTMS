<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Announcement extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'publisher_id',
        'department_id',
        'training_program_id',
        'survey_id',
    ];

    protected $casts = [
        'department_id' => 'integer',
        'training_program_id' => 'integer',
        'survey_id' => 'integer',
    ];

    public function trainingProgram(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class);
    }

    public function scopeOutsideProgramArchive(Builder $query): Builder
    {
        return $query->whereDoesntHave('trainingProgram', fn (Builder $program) => $program->whereNotNull('archived_at'));
    }

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    public function publisher()
    {
        return $this->belongsTo(User::class, 'publisher_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function audiences()
    {
        return $this->hasMany(AnnouncementAudience::class);
    }

    public function traineeAudience()
    {
        return $this->hasOne(AnnouncementAudience::class);
    }
}

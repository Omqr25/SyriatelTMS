<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AllocationRun extends Model
{
    public const IN_PROGRESS = ['queued', 'running'];

    public const WEIGHTS_VERSION = 'hybrid-v1';

    public const SCORING_CONFIGURATION = [
        'weights' => [
            'skills_semantic' => 0.35,
            'academic_semantic' => 0.15,
            'practical_semantic' => 0.20,
            'required_skills_lexical' => 0.20,
            'preferred_skills_lexical' => 0.10,
        ],
        'min_match_threshold' => 0.45,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scoring_configuration' => 'array',
            'review_snapshot' => 'array',
            'counts' => 'array',
            'unfilled_positions' => 'array',
            'position_titles' => 'array',
            'finished_at' => 'datetime',
        ];
    }

    public function results(): HasMany
    {
        return $this->hasMany(AllocationResult::class, 'run_id');
    }

    public function scopeForProgram(Builder $query, int $programId): Builder
    {
        return $query->where('program_id', $programId);
    }

    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereIn('status', self::IN_PROGRESS);
    }
}

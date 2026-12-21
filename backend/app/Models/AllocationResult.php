<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllocationResult extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'run_id'];

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'score_breakdown' => 'array',
            'alternatives' => 'array',
            'explanation' => 'array',
            'eligibility' => 'array',
            'uncertainty_flag' => 'boolean',
            'is_locked' => 'boolean',
            'review_reasons' => 'array',
            'disqualification_summary' => 'object',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EvaluationCriterion extends Model
{
    protected $table = 'evaluation_criteria';

    protected function casts(): array
    {
        return [
            'weight' => 'decimal:4',
            'display_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}

<?php

namespace App\Models;

use App\Enums\FormQuestionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SurveyQuestion extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => FormQuestionType::class,
            'required' => 'boolean',
            'max_length' => 'integer',
            'min_value' => 'decimal:4',
            'max_value' => 'decimal:4',
        ];
    }

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(SurveyQuestionOption::class)->orderBy('display_order')->orderBy('id');
    }
}

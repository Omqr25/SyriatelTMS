<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SurveyAnswer extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['numeric_value' => 'decimal:4'];
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(SurveyQuestion::class, 'survey_question_id');
    }

    public function options(): BelongsToMany
    {
        return $this->belongsToMany(SurveyQuestionOption::class, 'survey_answer_options')
            ->withPivot('survey_question_id')
            ->withTimestamps()
            ->orderBy('survey_question_options.display_order')
            ->orderBy('survey_question_options.id');
    }
}

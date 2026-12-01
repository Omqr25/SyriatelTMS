<?php

namespace App\Http\Requests\Evaluation;

use App\Services\Evaluation\EvaluationCatalog;
use Illuminate\Foundation\Http\FormRequest;

class StoreEvaluationRequest extends FormRequest
{
    public function rules(): array
    {
        return self::submissionRules();
    }

    public static function submissionRules(): array
    {
        return [
            'catalog_token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'answers' => ['required', 'array', 'list', 'min:1', 'max:'.EvaluationCatalog::MAX_CRITERIA],
            'answers.*' => ['required', 'array:criterion_id,rating,note'],
            'answers.*.criterion_id' => ['required', 'integer', 'min:1', 'distinct'],
            'answers.*.rating' => ['required', 'integer', 'between:1,5'],
            'answers.*.note' => ['nullable', 'string', 'max:1000'],
            'general_notes' => ['nullable', 'string', 'max:1000'],
            'potential_for_hiring' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return self::submissionMessages();
    }

    public static function submissionMessages(): array
    {
        return [
            'catalog_token.*' => __('evaluation.catalog_changed'),
            'answers.*' => __('evaluation.complete_criteria'),
            'answers.*.criterion_id.*' => __('evaluation.complete_criteria'),
            'answers.*.rating.*' => __('evaluation.invalid_rating'),
            'answers.*.note.*' => __('evaluation.invalid_notes'),
            'general_notes.*' => __('evaluation.invalid_notes'),
            'potential_for_hiring.*' => __('evaluation.hiring_required'),
        ];
    }
}

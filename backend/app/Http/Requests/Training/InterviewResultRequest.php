<?php

namespace App\Http\Requests\Training;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InterviewResultRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $recommended = $this->input('feedback.recommendation') === 'accepted';
        $tour = $this->boolean('feedback.tour_all_units');

        return [
            'evaluation' => ['required', 'numeric', 'between:0,100', 'decimal:0,2'],
            'feedback' => ['required', 'array:interviewer_position,strengths,weaknesses,recommendation,reason,hosting_entities,tour_all_units'],
            'feedback.interviewer_position' => ['sometimes', 'required', 'string', 'max:150'],
            'feedback.strengths' => ['required', 'string', 'max:2000'],
            'feedback.weaknesses' => ['required', 'string', 'max:2000'],
            'feedback.recommendation' => ['required', Rule::in(['accepted', 'not_accepted'])],
            'feedback.reason' => ['required', 'string', 'max:2000'],
            'feedback.tour_all_units' => [Rule::prohibitedIf(! $recommended), 'boolean:strict'],
            'feedback.hosting_entities' => [Rule::requiredIf($recommended && ! $tour), Rule::prohibitedIf(! $recommended || $tour), 'array', 'list', 'max:5'],
            'feedback.hosting_entities.*' => ['required', 'string', 'max:150', 'distinct:ignore_case'],
        ];
    }

    public function attributes(): array
    {
        return __('interview.attributes');
    }
}

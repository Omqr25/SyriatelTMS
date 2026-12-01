<?php

namespace App\Http\Requests\Evaluation;

use App\Enums\EvaluationRequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecideReevaluationRequest extends FormRequest
{
    public function rules(): array
    {
        $decision = [
            'decision' => ['required', Rule::in(EvaluationRequestStatus::cases())],
            'decision_note' => ['required', 'string', 'max:255'],
        ];

        return $this->input('decision') === EvaluationRequestStatus::ACCEPTED->value
            ? $decision + StoreEvaluationRequest::submissionRules()
            : $decision;
    }

    public function messages(): array
    {
        return StoreEvaluationRequest::submissionMessages() + [
            'decision.*' => __('evaluation.invalid_decision'),
            'decision_note.*' => __('evaluation.invalid_decision_note'),
        ];
    }
}

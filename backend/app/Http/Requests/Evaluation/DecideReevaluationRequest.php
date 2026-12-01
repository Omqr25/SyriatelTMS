<?php

namespace App\Http\Requests\Evaluation;

use App\Enums\EvaluationRequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecideReevaluationRequest extends FormRequest
{
    public function rules(): array
    {
        $accepted = $this->input('decision') === EvaluationRequestStatus::ACCEPTED->value;
        $decision = [
            'decision' => ['required', Rule::in([EvaluationRequestStatus::ACCEPTED, EvaluationRequestStatus::REJECTED])],
            'decision_note' => [$accepted ? 'nullable' : 'required', 'string', 'max:255'],
        ];

        return $accepted ? $decision + StoreEvaluationRequest::submissionRules() : $decision;
    }

    public function messages(): array
    {
        return StoreEvaluationRequest::submissionMessages() + [
            'decision.*' => __('evaluation.invalid_decision'),
            'decision_note.*' => __('evaluation.invalid_decision_note'),
        ];
    }
}

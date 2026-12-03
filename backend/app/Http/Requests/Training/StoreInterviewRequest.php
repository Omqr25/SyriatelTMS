<?php

namespace App\Http\Requests\Training;

use App\Services\Training\InterviewSchedule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreInterviewRequest extends FormRequest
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
        return [
            'trainer_id' => ['required', 'integer', 'exists:trainers,id'],
            'time' => ['required', 'date', 'after:now'],
            'duration_minutes' => ['sometimes', 'required', 'integer', Rule::in(InterviewSchedule::DURATIONS)],
            'location' => ['required', 'string', 'max:255'],
        ];
    }
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->hasAny(['time', 'duration_minutes'])) {
                    return;
                }

                $error = app(InterviewSchedule::class)->validationError(
                    InterviewSchedule::localTime($this->input('time')),
                    (int) $this->input('duration_minutes', InterviewSchedule::DEFAULT_DURATION),
                );
                if ($error !== null) {
                    $validator->errors()->add('time', __($error));
                }
            },
        ];
    }
}

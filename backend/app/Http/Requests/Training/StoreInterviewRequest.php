<?php

namespace App\Http\Requests\Training;

use App\Models\Interview;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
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
            'duration_minutes' => [
                'sometimes', 'required', 'integer',
                'between:'.Interview::MIN_DURATION_MINUTES.','.Interview::MAX_DURATION_MINUTES,
            ],
            'location' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'duration_minutes.*' => __('interview.duration_range'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->has('time') || ! $this->filled('time')) {
                    return;
                }

                $time = Carbon::parse($this->input('time'))->setTimezone(config('app.timezone'));

                if ($time->isFriday() || $time->isSaturday()) {
                    $validator->errors()->add('time', __('interview.non_working_day'));

                    return;
                }

                $start = $time->copy()->setTime(8, 30);
                $end = $time->copy()->setTime(15, 0);
                if ($time->lt($start) || $time->gt($end)) {
                    $validator->errors()->add(
                        'time',
                        __('interview.scheduling_hours')
                    );
                }
            },
        ];
    }
}

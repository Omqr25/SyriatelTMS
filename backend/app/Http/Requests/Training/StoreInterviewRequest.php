<?php

namespace App\Http\Requests\Training;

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
            'time' => [
                'bail', 'required', 'string',
                'regex:/^\d{4}-\d{2}-\d{2}[ T](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,6})?)?(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)?$/D',
                'date', 'after:now',
            ],
            'duration_minutes' => 'required|integer|min:15|max:180',
            'location' => ['required', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            ...($this->isMethod('PATCH') ? ['schedule_version' => 'required|integer|min:0'] : []),
        ];
    }

    public function messages(): array
    {
        return [
            'time.regex' => __('interview.invalid_time'),
            'time.date' => __('interview.invalid_time'),
            'time.after' => __('interview.scheduling_future'),
            'duration_minutes.*' => __('interview.duration_range'),
            'latitude.*' => __('interview.invalid_coordinates'),
            'longitude.*' => __('interview.invalid_coordinates'),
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

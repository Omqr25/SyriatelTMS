<?php

namespace App\Http\Requests\Attendance;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateVacationRequest extends FormRequest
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
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'end_date'   => ['sometimes', 'required', 'date_format:Y-m-d'],
            'reason'     => ['sometimes', 'required', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return ['reason.max' => __('vacation_request.reason_max')];
    }
}

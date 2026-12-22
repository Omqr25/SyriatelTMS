<?php

namespace App\Http\Requests\Task;

use Illuminate\Foundation\Http\FormRequest;

abstract class ProgramRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'deadline' => ['missing'],
            'start_date' => ['missing'],
            'end_date' => ['missing'],
            'training_program_id' => ['missing'],
            'trainer_id' => ['missing'],
            'title' => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:1000'],
            'phases.*.name' => ['required', 'string', 'max:100'],
            'phases.*.description' => ['required', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return __('plan_validation.program');
    }
}

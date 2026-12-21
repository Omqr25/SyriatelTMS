<?php

namespace App\Http\Requests\Task;

class UpdateProgramRequest extends ProgramRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'deadline' => ['sometimes', 'required', 'date_format:Y-m-d', 'after:today'],
            'phases' => ['sometimes', 'array', 'list'],
            'phases.*.id' => ['sometimes', 'integer', 'distinct'],
        ];
    }
}

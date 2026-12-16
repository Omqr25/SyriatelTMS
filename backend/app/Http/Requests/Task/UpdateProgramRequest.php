<?php

namespace App\Http\Requests\Task;

class UpdateProgramRequest extends ProgramRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'deadline' => ['sometimes', 'required', 'date', 'after:today'],
            'phases' => ['sometimes', 'array', 'list'],
            'phases.*.id' => ['sometimes', 'integer', 'distinct'],
        ];
    }
}

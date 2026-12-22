<?php

namespace App\Http\Requests\Task;

class UpdateProgramRequest extends ProgramRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'phases' => ['sometimes', 'array', 'list'],
            'phases.*' => ['array:id,name,description'],
            'phases.*.id' => ['sometimes', 'integer', 'distinct'],
        ];
    }
}

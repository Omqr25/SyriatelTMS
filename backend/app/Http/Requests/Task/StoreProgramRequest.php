<?php

namespace App\Http\Requests\Task;

class StoreProgramRequest extends ProgramRequest
{
    public function rules(): array
    {
        $taskRules = StoreTaskRequest::taskRules();
        $fields = array_filter(array_keys($taskRules), fn ($key) => !str_contains($key, '.'));
        $rules = parent::rules() + [
            'start_date' => ['required', 'date_format:Y-m-d'],
            'deadline' => ['required', 'date_format:Y-m-d', 'after:today'],
            'phases' => ['required', 'array', 'list', 'min:1'],
            'phases.*' => ['array:name,description,tasks'],
            'phases.*.tasks' => ['sometimes', 'array', 'list', 'max:50'],
            'phases.*.tasks.*' => ['array:'.implode(',', $fields)],
        ];
        foreach ($taskRules as $field => $constraints) {
            $rules['phases.*.tasks.*.'.$field] = array_map(
                fn ($rule) => $rule === 'prohibits:trainee_ids' ? 'prohibits:phases.*.tasks.*.trainee_ids' : $rule,
                $constraints,
            );
        }

        return $rules;
    }

    public function messages(): array
    {
        $messages = parent::messages();
        foreach (__('plan_validation.task') as $field => $message) {
            $messages['phases.*.tasks.*.'.$field] = __('plan_validation.staged', ['message' => $message]);
        }

        return $messages;
    }
}

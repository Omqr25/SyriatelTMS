<?php

namespace App\Http\Requests\Surveys;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CloneSurveyRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('title'))) {
            $this->merge(['title' => Str::trim($this->input('title'))]);
        }
    }

    public function rules(): array
    {
        return [
            'training_program_id' => ['sometimes', 'required', 'integer', Rule::exists('training_programs', 'id')],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
        ];
    }
}

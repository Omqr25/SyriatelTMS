<?php

namespace App\Http\Requests\Training;

use App\Enums\City;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MatchingPositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];
        $list = ['sometimes', 'array', 'list', 'max:100'];
        $item = ['required', 'string', 'max:255'];

        return [
            'expected_revision' => [$this->route('definition') ? 'required' : 'sometimes', 'integer', 'min:1'],
            'enabled' => ['sometimes', 'boolean'],
            'department_id' => [...$required, 'integer', Rule::exists('departments', 'id')],
            'title' => [...$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:16000'],
            'responsibilities' => ['sometimes', 'nullable', 'string', 'max:16000'],
            'required_skills' => $list,
            'required_skills.*' => $item,
            'preferred_skills' => $list,
            'preferred_skills.*' => $item,
            'target_majors' => $list,
            'target_majors.*' => $item,
            'academic_level' => ['sometimes', 'nullable', 'string', 'max:255'],
            'experience_level' => ['sometimes', 'nullable', 'string', 'max:255'],
            'constraints' => ['sometimes', 'nullable', 'array:allowed_cities,min_gpa,min_year_of_study,requires_full_time_commitment,required_majors,must_have_keywords'],
            'constraints.allowed_cities' => $list,
            'constraints.allowed_cities.*' => ['required', Rule::enum(City::class)],
            'constraints.min_gpa' => ['sometimes', 'nullable', 'numeric', 'between:0,100'],
            'constraints.min_year_of_study' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'constraints.requires_full_time_commitment' => ['sometimes', 'boolean'],
            'constraints.required_majors' => $list,
            'constraints.required_majors.*' => $item,
            'constraints.must_have_keywords' => $list,
            'constraints.must_have_keywords.*' => $item,
            'min_seats' => ['sometimes', 'required', 'integer', 'min:0', 'max:4294967295'],
            'max_seats' => [...$required, 'integer', 'min:1', 'max:4294967295'],
        ];
    }
}

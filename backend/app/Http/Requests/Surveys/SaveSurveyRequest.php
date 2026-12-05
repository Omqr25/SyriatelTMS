<?php

namespace App\Http\Requests\Surveys;

use App\Enums\FormQuestionType;
use App\Services\Training\ApplicationFormNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveSurveyRequest extends FormRequest
{
    public function rules(): array
    {
        $updating = $this->isMethod('PUT');

        return [
            'expected_revision' => [$updating ? 'required' : 'prohibited', 'integer', 'min:1'],
            'training_program_id' => ['required', 'integer', Rule::exists('training_programs', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'is_anonymous' => ['sometimes', 'boolean'],
            'include_completed_trainees' => ['sometimes', 'boolean'],
            'include_late_joiners' => ['sometimes', 'boolean'],
            'duration_value' => ['sometimes', 'integer', 'min:1', 'max:4294967295'],
            'duration_unit' => ['sometimes', Rule::in(['h', 'd'])],
            'questions' => [$updating ? 'present' : 'sometimes', 'array', 'list'],
            'questions.*' => ['required', 'array:id,prompt,helper_text,type,required,max_length,min_value,max_value,ui_variant,options'],
            'questions.*.id' => [$updating ? 'nullable' : 'prohibited', 'integer', 'min:1', 'distinct'],
            'questions.*.prompt' => ['required', 'string', 'max:255'],
            'questions.*.helper_text' => ['nullable', 'string', 'max:2000'],
            'questions.*.type' => ['required', Rule::enum(FormQuestionType::class)],
            'questions.*.required' => ['required', 'boolean'],
            'questions.*.max_length' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'questions.*.min_value' => ['nullable'],
            'questions.*.max_value' => ['nullable'],
            'questions.*.ui_variant' => ['nullable', Rule::in(['rating_5', 'rating_10', 'radio', 'checkbox'])],
            'questions.*.options' => ['sometimes', 'array', 'list'],
            'questions.*.options.*' => ['required', 'array:id,label'],
            'questions.*.options.*.id' => [$updating ? 'nullable' : 'prohibited', 'integer', 'min:1', 'distinct'],
            'questions.*.options.*.label' => ['required', 'string', 'max:255'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (Str::trim($validator->getData()['title']) === '') {
                $validator->errors()->add('title', __('application_form.meaningful'));
            }

            foreach ($validator->getData()['questions'] ?? [] as $index => $question) {
                $key = "questions.$index";
                $type = FormQuestionType::from($question['type']);
                if (Str::trim($question['prompt']) === '') {
                    $validator->errors()->add("$key.prompt", __('application_form.meaningful'));
                }

                foreach ($question['options'] ?? [] as $optionIndex => $option) {
                    if (Str::trim($option['label']) === '') {
                        $validator->errors()->add("$key.options.$optionIndex.label", __('application_form.meaningful'));
                    }
                }

                if (! $type->isChoice() && ! empty($question['options'])) {
                    $validator->errors()->add("$key.options", __('application_form.options_choice_only'));
                }

                if ($type !== FormQuestionType::Text && isset($question['max_length'])) {
                    $validator->errors()->add("$key.max_length", __('survey_builder.length_text_only'));
                }

                $this->validateBounds($validator, $question, $key, $type);
                $this->validateVariant($validator, $question, $key, $type);
            }
        }];
    }

    private function validateBounds(Validator $validator, array $question, string $key, FormQuestionType $type): void
    {
        $bounds = [];
        foreach (['min_value', 'max_value'] as $bound) {
            if (! isset($question[$bound])) {
                continue;
            }
            if ($type !== FormQuestionType::Number) {
                $validator->errors()->add("$key.$bound", __('application_form.bounds_number_only'));
            } elseif (($bounds[$bound] = ApplicationFormNumber::parse($question[$bound])) === null) {
                $validator->errors()->add("$key.$bound", __('application_form.number_format'));
            }
        }

        if (isset($bounds['min_value'], $bounds['max_value']) && $bounds['min_value']->isGreaterThan($bounds['max_value'])) {
            $validator->errors()->add("$key.max_value", __('application_form.bounds_order'));
        }
    }

    private function validateVariant(Validator $validator, array $question, string $key, FormQuestionType $type): void
    {
        $variant = $question['ui_variant'] ?? null;
        $expectedType = match ($variant) {
            'rating_5', 'rating_10' => FormQuestionType::Number,
            'radio' => FormQuestionType::SingleChoice,
            'checkbox' => FormQuestionType::MultipleChoice,
            default => $type,
        };

        if ($type !== $expectedType) {
            $validator->errors()->add("$key.ui_variant", __('survey_builder.variant_type'));
        }

        if ($type === FormQuestionType::Number && in_array($variant, ['rating_5', 'rating_10'], true)) {
            $max = $variant === 'rating_5' ? 5 : 10;
            foreach (['min_value' => 1, 'max_value' => $max] as $bound => $expected) {
                if (isset($question[$bound]) && ! ApplicationFormNumber::parse($question[$bound])?->isEqualTo($expected)) {
                    $validator->errors()->add("$key.$bound", __('survey_builder.rating_bounds', ['max' => $max]));
                }
            }
        }
    }
}

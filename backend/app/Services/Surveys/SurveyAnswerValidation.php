<?php

namespace App\Services\Surveys;

use App\Enums\FormQuestionType;
use App\Models\SurveyQuestion;
use App\Services\Training\ApplicationFormNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SurveyAnswerValidation
{
    public function validateInput(array $input): array
    {
        return Validator::make($input, [
            'expected_revision' => ['sometimes', 'integer', 'min:0'],
            'answers' => ['present', 'array', 'list'],
            'answers.*' => ['array:question_id,text_value,numeric_value,option_ids'],
            'answers.*.question_id' => ['required', 'integer', 'min:1'],
            'answers.*.text_value' => ['sometimes', 'nullable'],
            'answers.*.numeric_value' => ['sometimes', 'nullable'],
            'answers.*.option_ids' => ['sometimes', 'array', 'list'],
            'answers.*.option_ids.*' => ['integer', 'min:1'],
        ], [
            'answers.*' => __('survey_responses.invalid_answer'),
        ])->validate();
    }

    public function answers(Collection $questions, array $input, bool $final): array
    {
        $questions = $questions->keyBy('id');
        $answers = [];
        $seen = [];
        $errors = [];

        foreach ($input as $index => $entry) {
            $questionId = (int) $entry['question_id'];
            $question = $questions->get($questionId);
            $key = "answers.$index";

            if (isset($seen[$questionId])) {
                $errors["$key.question_id"] = __('survey_responses.duplicate_question');

                continue;
            }
            $seen[$questionId] = true;

            if (! $question) {
                $errors["$key.question_id"] = __('survey_responses.unknown_question');

                continue;
            }

            $valueKey = $this->valueKey($question->type);
            if (array_diff(array_keys($entry), ['question_id', $valueKey])) {
                $errors["$key.$valueKey"] = __('survey_responses.invalid_answer');

                continue;
            }

            $value = $entry[$valueKey] ?? null;
            $error = $this->valueError($question, $value);
            if ($error !== null) {
                $errors["$key.$valueKey"] = $error;

                continue;
            }
            if ($value !== null && $value !== '' && $value !== []) {
                $answers[$questionId] = [$valueKey => $value];
            }
        }

        if ($final) {
            foreach ($questions as $question) {
                if ($question->required && ! isset($answers[$question->id])) {
                    $errors["questions.{$question->id}"] = __('survey_responses.required');
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $answers;
    }

    private function valueKey(FormQuestionType $type): string
    {
        return match ($type) {
            FormQuestionType::Text => 'text_value',
            FormQuestionType::Number => 'numeric_value',
            FormQuestionType::SingleChoice, FormQuestionType::MultipleChoice => 'option_ids',
        };
    }

    private function valueError(SurveyQuestion $question, mixed &$value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($question->type) {
            FormQuestionType::Text => $this->textError($question, $value),
            FormQuestionType::Number => $this->numberError($question, $value),
            FormQuestionType::SingleChoice, FormQuestionType::MultipleChoice => $this->choicesError($question, $value),
        };
    }

    private function textError(SurveyQuestion $question, mixed &$value): ?string
    {
        if (! is_string($value)) {
            return __('survey_responses.invalid_answer');
        }

        $value = Str::trim($value);
        $limit = $question->max_length ?? 500;

        return Str::length($value) > $limit ? __('survey_responses.text_length', ['max' => $limit]) : null;
    }

    private function numberError(SurveyQuestion $question, mixed &$value): ?string
    {
        $number = ApplicationFormNumber::parse($value);
        if ($number === null) {
            return __('application_form.number_format');
        }
        if ($question->min_value !== null && $number->isLessThan($question->min_value)) {
            return __('application_form.number_min', ['min' => $question->min_value]);
        }
        if ($question->max_value !== null && $number->isGreaterThan($question->max_value)) {
            return __('application_form.number_max', ['max' => $question->max_value]);
        }

        $value = (string) $number;

        return null;
    }

    private function choicesError(SurveyQuestion $question, mixed &$value): ?string
    {
        $value = array_map('intval', $value);
        if ($question->type === FormQuestionType::SingleChoice && count($value) > 1) {
            return __('survey_responses.single_choice');
        }
        if (count($value) !== count(array_unique($value)) || array_diff($value, $question->options->modelKeys())) {
            return __('application_form.invalid_options');
        }

        return null;
    }
}

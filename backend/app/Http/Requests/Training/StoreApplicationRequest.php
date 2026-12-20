<?php

namespace App\Http\Requests\Training;

use App\Enums\City;
use App\Enums\FieldOfStudy;
use App\Enums\HowHeard;
use App\Enums\YearOfStudy;
use App\Services\File\UploadValidator;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use JsonException;
use stdClass;

class StoreApplicationRequest extends FormRequest
{
    public const MINIMUM_AGE = 20;

    public const MAXIMUM_AGE = 120;

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }

        $answers = $this->input('answers');
        if (! is_string($answers)) {
            return;
        }

        try {
            $decoded = json_decode($answers, false, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return;
        }

        if (is_array($decoded)) {
            $this->merge(['answers' => array_map(
                fn ($entry) => $entry instanceof stdClass ? (array) $entry : $entry,
                $decoded,
            )]);
        }
    }

    public function messages(): array
    {
        $messages = [
            'birth_date.date_format' => __('application_form.birth_date_invalid'),
            'birth_date.after_or_equal' => __('application_form.birth_date_too_old', ['max' => self::MAXIMUM_AGE]),
            'birth_date.before' => __('application_form.birth_date_too_recent', ['min' => self::MINIMUM_AGE]),
        ];

        foreach (['cv', 'personal_photo', 'national_id', 'academic_qualification'] as $field) {
            $file = $this->file($field);
            if (! $file instanceof UploadedFile || $file->isValid()) {
                continue;
            }

            $message = match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'size',
                UPLOAD_ERR_PARTIAL => 'partial',
                UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'server',
                default => 'failed',
            };
            $messages["{$field}.uploaded"] = __("application_upload.{$message}");
        }

        return $messages;
    }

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
        $programId = $this->integer('training_program_id');
        $today = today()->toImmutable();
        return [
            'training_program_id' => ['required', 'integer', 'exists:training_programs,id'],
            ...self::answerRules(),
            'full_name' => ['required', 'string', 'max:30'],
            'email' => ['required', 'email', 'unique:users,email',
                Rule::unique('applications', 'email')->where('training_program_id', $programId),
            ],
            'phone_number' => ['required', 'string', 'max:10', 'regex:/^09[0-9]{8}$/',
                Rule::unique('applications', 'phone_number')->where('training_program_id', $programId),
            ],
            'birth_date' => [
                'bail', 'required', 'date_format:Y-m-d',
                'after_or_equal:'.$today->subYearsNoOverflow(self::MAXIMUM_AGE)->toDateString(),
                'before:'.$today->subYears(self::MINIMUM_AGE)->toDateString(),
            ],
            'city' => ['required', Rule::enum(City::class)],
            'year_of_study' => ['required', Rule::enum(YearOfStudy::class)],
            'gpa' => ['required', 'numeric', 'between:0,100'],
            'commitment' => ['required', 'boolean'],
            'previous_training' => ['required', 'boolean'],
            'how_heard' => ['required', Rule::enum(HowHeard::class)],
            'additional_info' => ['nullable', 'string','max:100'],
            'cv' => ['required', 'file', 'mimes:pdf', 'max:5120'],
            'national_id' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'academic_qualification' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'personal_photo' => ['required', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'home_address' => ['required', 'string','max:200'],
            'university'   =>['required', 'string','max:30'],
            'field_of_study' => ['required', 'string',Rule::enum(FieldOfStudy::class)],
            'academic_major' => ['required', 'string', 'max:30'],
            'technical_skills' => ['required', 'string','max:100'],
            'national_id_number' => ['required', 'numeric', 'regex:/^[0-9]{11}$/', 'unique:applicant_identities,national_id_number'],
        ];
    }

    public static function answerRules(): array
    {
        $identifier = static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value) && ! is_string($value)) {
                $fail('validation.integer')->translate();
            }
        };

        return [
            'application_form_id' => ['bail', 'sometimes', 'nullable', $identifier, 'integer', 'min:1'],
            'answers' => ['sometimes', 'array', 'list'],
            'answers.*' => ['required', 'array:question_id,text_value,numeric_value,option_ids'],
            'answers.*.question_id' => ['bail', 'required', $identifier, 'integer', 'min:1', 'distinct'],
            'answers.*.text_value' => ['sometimes', 'string'],
            'answers.*.numeric_value' => ['sometimes'],
            'answers.*.option_ids' => ['sometimes', 'array', 'list'],
            'answers.*.option_ids.*' => ['bail', 'required', $identifier, 'integer', 'min:1'],
        ];
    }

    protected function passedValidation(): void
    {
        app(UploadValidator::class)->validate($this->only(['cv', 'national_id', 'academic_qualification', 'personal_photo']));
    }
}

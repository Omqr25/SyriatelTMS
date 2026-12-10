<?php

namespace App\Services\Surveys;

use App\Services\Training\ProgramLifecycleGuard;
use App\Exceptions\ProgramLifecycleConflict;
use App\Enums\FormQuestionType;
use App\Enums\SurveyStatus;
use App\Exceptions\SurveyStale;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Services\Training\ApplicationFormNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SurveyBuilder
{
    private const SURVEY_FIELDS = [
        'training_program_id',
        'title',
        'description',
        'is_anonymous',
        'include_completed_trainees',
        'include_late_joiners',
        'duration_value',
        'duration_unit',
    ];

    public function __construct(private readonly SurveyRoster $roster) {}

    public function create(int $userId, array $data): Survey
    {
        return DB::transaction(function () use ($userId, $data): Survey {
            $this->guardDestination((int) $data['training_program_id'], (bool) ($data['include_completed_trainees'] ?? false));
            $survey = Survey::query()->create($this->surveyFields($data) + ['created_by' => $userId]);
            $this->syncQuestions($survey, $data['questions'] ?? []);

            return $survey;
        }, attempts: 3);
    }

    public function update(Survey $survey, array $data): Survey
    {
        return DB::transaction(function () use ($survey, $data): Survey {
            $locked = Survey::lockForLifecycle($survey->getKey());
            $this->assertRevision($locked, (int) $data['expected_revision']);
            $this->roster->ensureOperational($locked->trainingProgram, (bool) ($data['include_completed_trainees'] ?? $locked->include_completed_trainees));
            $this->assertDraft($locked);
            if ((int) $data['training_program_id'] !== $locked->training_program_id) {
                throw new ProgramLifecycleConflict('PROGRAM_CONTEXT_MISMATCH');
            }
            $locked->update($this->surveyFields($data) + ['revision' => $locked->revision + 1]);
            $this->syncQuestions($locked, $data['questions']);

            return $locked;
        }, attempts: 3);
    }

    public function delete(Survey $survey): void
    {
        DB::transaction(function () use ($survey): void {
            $locked = Survey::lockForLifecycle($survey->getKey());
            $this->roster->ensureOperational($locked->trainingProgram, $locked->include_completed_trainees);
            $this->assertDraft($locked);
            $locked->delete();
        }, attempts: 3);
    }

    public function clone(Survey $source, int $userId, array $data): Survey
    {
        return DB::transaction(function () use ($source, $userId, $data): Survey {
            $destination = app(ProgramLifecycleGuard::class)->lock((int) $data['training_program_id']);
            $source = Survey::query()->lockForUpdate()->findOrFail($source->getKey());
            abort_unless(in_array($source->status, [SurveyStatus::CLOSED, SurveyStatus::ARCHIVED], true), 409, __('survey_builder.history_only'));

            $this->roster->ensureOperational($destination, $source->include_completed_trainees);
            $draft = Survey::query()->create($this->surveyFields($data + $source->only(self::SURVEY_FIELDS)) + [
                'created_by' => $userId,
                'source_survey_id' => $source->getKey(),
            ]);
            foreach ($source->load('questions.options')->questions as $question) {
                $copy = $question->replicate(['survey_id', 'origin_question_id'])->unsetRelation('options');
                $copy->origin_question_id = $question->origin_question_id ?? $question->getKey();
                $draft->questions()->save($copy);

                foreach ($question->options as $option) {
                    $copy->options()->save($option->replicate(['survey_question_id']));
                }
            }

            return $draft;
        }, attempts: 3);
    }

    private function guardDestination(int $id, bool $includeCompleted): void
    {
        $guard = app(ProgramLifecycleGuard::class);
        $this->roster->ensureOperational($guard->lock($id), $includeCompleted);
    }

    public function history(?int $programId = null, ?string $scope = null): Builder
    {
        return Survey::query()
            ->whereIn('status', [SurveyStatus::CLOSED, SurveyStatus::ARCHIVED])
            ->whereHas('questions')
            ->when($programId !== null && $scope === 'same', fn (Builder $query) => $query->where('training_program_id', $programId))
            ->when($programId !== null && $scope === 'other', fn (Builder $query) => $query->whereNot('training_program_id', $programId))
            ->latest('published_at')
            ->latest('id');
    }

    public function definition(Survey $survey): array
    {
        $survey->load(['trainingProgram:id,name', 'questions.options']);

        return $survey->toArray() + ['eligible_count' => $survey->published_at
            ? SurveyAnalytics::counts($survey)['eligible']
            : $this->roster->forSurvey($survey)->count()];
    }

    public function assertRevision(Survey $survey, int $expectedRevision): void
    {
        if ($survey->revision !== $expectedRevision) {
            throw new SurveyStale;
        }
    }

    public function assertPublishable(Survey $survey): void
    {
        $questions = $survey->load('questions.options')->questions;
        if ($questions->isEmpty()) {
            throw ValidationException::withMessages(['questions' => __('application_form.questions_required')]);
        }

        $errors = [];
        foreach ($questions as $index => $question) {
            $min = match ($question->type) {
                FormQuestionType::SingleChoice => 2,
                FormQuestionType::MultipleChoice => 1,
                default => 0,
            };
            if ($question->options->count() < $min) {
                $errors["questions.$index.options"] = __('survey_builder.options_min', ['min' => $min]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function assertDraft(Survey $survey): void
    {
        abort_unless($survey->status === SurveyStatus::DRAFT, 409, __('survey_builder.frozen'));
    }

    private function surveyFields(array $data): array
    {
        $fields = Arr::only($data, self::SURVEY_FIELDS);
        $fields['title'] = Str::trim($fields['title']);
        if (isset($fields['description'])) {
            $fields['description'] = Str::trim($fields['description']);
        }

        return $fields;
    }

    private function syncQuestions(Survey $survey, array $questions): void
    {
        $existing = $survey->questions()->with('options')->get()->keyBy('id');
        foreach ($questions as $order => $data) {
            $id = $data['id'] ?? null;
            $question = $id === null ? $survey->questions()->make() : $existing->pull($id);
            if ($question === null) {
                throw ValidationException::withMessages(["questions.$order.id" => __('survey_builder.question_owner')]);
            }

            $type = FormQuestionType::from($data['type']);
            $variant = $data['ui_variant'] ?? null;
            $ratingMax = match ($variant) {
                'rating_5' => 5,
                'rating_10' => 10,
                default => null,
            };
            $question->fill([
                'prompt' => Str::trim($data['prompt']),
                'helper_text' => isset($data['helper_text']) ? Str::trim($data['helper_text']) : null,
                'type' => $type,
                'required' => $data['required'],
                'display_order' => $order,
                'max_length' => $type === FormQuestionType::Text ? ($data['max_length'] ?? 500) : null,
                'min_value' => ApplicationFormNumber::parse($data['min_value'] ?? ($ratingMax === null ? null : 1))?->__toString(),
                'max_value' => ApplicationFormNumber::parse($data['max_value'] ?? $ratingMax)?->__toString(),
                'ui_variant' => $variant,
            ])->save();
            $this->syncOptions($question, $data['options'] ?? [], $order);
        }

        if ($existing->isNotEmpty()) {
            $survey->questions()->whereKey($existing->modelKeys())->delete();
        }
    }

    private function syncOptions(SurveyQuestion $question, array $options, int $questionOrder): void
    {
        $existing = $question->loadMissing('options')->options->keyBy('id');
        foreach ($options as $order => $data) {
            $id = $data['id'] ?? null;
            $option = $id === null ? $question->options()->make() : $existing->pull($id);
            if ($option === null) {
                throw ValidationException::withMessages(["questions.$questionOrder.options.$order.id" => __('survey_builder.option_owner')]);
            }

            $option->fill([
                'label' => Str::trim($data['label']),
                'display_order' => $order,
            ])->save();
        }

        if ($existing->isNotEmpty()) {
            $question->options()->whereKey($existing->modelKeys())->delete();
        }
    }
}

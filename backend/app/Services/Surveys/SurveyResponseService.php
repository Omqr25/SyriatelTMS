<?php

namespace App\Services\Surveys;

use App\Enums\SurveyParticipationStatus;
use App\Enums\SurveyResponseStatus;
use App\Enums\SurveyStatus;
use App\Exceptions\ErrorException;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyQuestionOption;
use App\Models\SurveyRecipient;
use App\Models\SurveyResponse;
use App\Models\User;
use App\Policies\SurveyPolicy;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SurveyResponseService
{
    public function __construct(private SurveyPolicy $policy, private SurveyAnswerValidation $validation, private SurveyRoster $roster) {}

    public function list(User $user): array
    {
        $surveys = $this->policy->visibleSurveys($user)
            ->with(['responses' => fn ($responses) => $responses->where('trainee_id', $user->trainee?->id)])
            ->orderByDesc('opens_at')
            ->orderByDesc('id')
            ->get();

        return $surveys->map(fn (Survey $survey) => $this->data(
            $survey,
            $survey->recipients->first(),
            $survey->responses->first(),
        ))->all();
    }

    public function show(int $id, User $user): array
    {
        $survey = Survey::query()->findOrFail($id);
        $recipient = $this->policy->recipient($survey, $user);
        $response = $survey->responses()->where('trainee_id', $recipient->trainee_id)->first();

        return $this->detail($survey, $recipient, $response);
    }

    public function store(int $id, User $user, array $input, bool $final): array
    {
        return DB::transaction(function () use ($id, $user, $input, $final) {
            $survey = Survey::lockForLifecycle($id);
            $recipient = $this->policy->recipient($survey, $user, lock: true);
            $this->roster->ensureOperational($survey->trainingProgram, $survey->include_completed_trainees);
            $this->ensureOpen($survey);
            if ($recipient->participation_status === SurveyParticipationStatus::SUBMITTED) {
                throw new ErrorException(__('survey_responses.already_submitted'), 409, ['reason' => 'survey_already_submitted']);
            }

            $response = $survey->responses()->lockForUpdate()->firstOrNew(['trainee_id' => $recipient->trainee_id]);
            if ($response->submitted_at !== null) {
                throw new ErrorException(__('survey_responses.already_submitted'), 409, ['reason' => 'survey_already_submitted']);
            }

            $input = $this->validation->validateInput($input);
            $revision = $response->exists ? (int) $response->revision : 0;
            if (isset($input['expected_revision']) && (int) $input['expected_revision'] !== $revision) {
                throw new ErrorException(__('survey_responses.stale'), 409, ['reason' => 'survey_response_stale']);
            }

            $survey->load('questions.options');
            $answers = $this->validation->answers($survey->questions, $input['answers'], $final);
            $now = now();
            $this->ensureOpen($survey, $now);

            $anonymous = $final && $survey->is_anonymous;
            if ($anonymous) {
                if ($response->exists) {
                    $response->delete();
                }
                $response = $survey->responses()->make(['anonymous_key' => (string) Str::uuid()]);
                $response->timestamps = false;
            }

            $response->status = $final ? SurveyResponseStatus::SUBMITTED : SurveyResponseStatus::DRAFT;
            $response->revision = $anonymous ? 1 : $revision + 1;
            if (! $anonymous) {
                $response->last_saved_at = $now;
                $response->submitted_at = $final ? $now : null;
            }
            $response->save();

            if (! $anonymous) {
                $response->answers()->delete();
            }
            foreach ($answers as $questionId => $value) {
                $answer = $response->answers()->make([
                    'survey_id' => $survey->id,
                    'survey_question_id' => $questionId,
                    'text_value' => $value['text_value'] ?? null,
                    'numeric_value' => $value['numeric_value'] ?? null,
                ]);
                $answer->timestamps = ! $anonymous;
                $answer->save();
                if (isset($value['option_ids'])) {
                    $pivot = ['survey_question_id' => $questionId];
                    if ($anonymous) {
                        $pivot += ['created_at' => null, 'updated_at' => null];
                    }
                    $answer->options()->attach($value['option_ids'], $pivot);
                }
            }

            $recipient->participation_status = $final ? SurveyParticipationStatus::SUBMITTED : SurveyParticipationStatus::DRAFT;
            if ($final) {
                $recipient->submitted_at = $now;
            } else {
                $recipient->draft_started_at ??= $now;
            }
            $recipient->save();

            return $this->detail($survey, $recipient, $response);
        }, attempts: 3);
    }

    private function ensureOpen(Survey $survey, ?CarbonInterface $now = null): void
    {
        if ($this->effectiveStatus($survey, $now ?? now()) !== SurveyStatus::OPEN) {
            throw new ErrorException(__('survey_responses.closed'), 409, ['reason' => 'survey_closed']);
        }
    }

    private function effectiveStatus(Survey $survey, CarbonInterface $now): SurveyStatus
    {
        if ($survey->status === SurveyStatus::OPEN && ($survey->closes_at === null || $survey->closes_at->lessThanOrEqualTo($now))) {
            return SurveyStatus::CLOSED;
        }

        return $survey->status;
    }

    private function data(Survey $survey, SurveyRecipient $recipient, ?SurveyResponse $response): array
    {
        $status = $this->effectiveStatus($survey, now());

        return [
            'id' => $survey->id,
            'title' => $survey->title,
            'description' => $survey->description,
            'status' => $status->value,
            'training_program_id' => $survey->training_program_id,
            'is_anonymous' => $survey->is_anonymous,
            'opens_at' => $survey->opens_at?->toIso8601String(),
            'closes_at' => $survey->closes_at?->toIso8601String(),
            'participation_status' => $recipient->participation_status->value,
            'submitted_at' => $recipient->submitted_at?->toIso8601String(),
            'last_saved_at' => $response?->last_saved_at?->toIso8601String(),
            'can_respond' => $status === SurveyStatus::OPEN && $recipient->participation_status !== SurveyParticipationStatus::SUBMITTED,
        ];
    }

    private function detail(Survey $survey, SurveyRecipient $recipient, ?SurveyResponse $response): array
    {
        $survey->loadMissing('questions.options');
        $isAnonymousReceipt = $survey->is_anonymous && $recipient->participation_status === SurveyParticipationStatus::SUBMITTED;
        $response = $isAnonymousReceipt ? null : $response;
        $data = $this->data($survey, $recipient, $response);

        $data['questions'] = $survey->questions->map(fn (SurveyQuestion $question) => [
            'id' => $question->id,
            'prompt' => $question->prompt,
            'helper_text' => $question->helper_text,
            'type' => $question->type->value,
            'required' => $question->required,
            'display_order' => $question->display_order,
            'max_length' => $question->max_length,
            'min_value' => $question->min_value,
            'max_value' => $question->max_value,
            'ui_variant' => $question->ui_variant,
            'options' => $question->options->map(fn (SurveyQuestionOption $option) => [
                'id' => $option->id,
                'label' => $option->label,
                'display_order' => $option->display_order,
            ])->all(),
        ])->all();

        $data['response'] = match (true) {
            $isAnonymousReceipt => [
                'status' => SurveyResponseStatus::SUBMITTED->value,
                'revision' => null,
                'last_saved_at' => null,
                'submitted_at' => $data['submitted_at'],
                'answers' => [],
            ],
            $response !== null => [
                'status' => $response->status->value,
                'revision' => $response->revision,
                'last_saved_at' => $data['last_saved_at'],
                'submitted_at' => $data['submitted_at'],
                'answers' => $response->loadMissing('answers.options')->answers->map(fn (SurveyAnswer $answer) => [
                    'question_id' => $answer->survey_question_id,
                    'text_value' => $answer->text_value,
                    'numeric_value' => $answer->numeric_value,
                    'option_ids' => $answer->options->modelKeys(),
                ])->all(),
            ],
            default => null,
        };

        return $data;
    }
}

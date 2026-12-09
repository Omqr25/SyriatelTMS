<?php

namespace App\Policies;

use App\Enums\SurveyParticipationStatus;
use App\Enums\SurveyStatus;
use App\Models\Survey;
use App\Models\SurveyRecipient;
use App\Models\User;
use App\Services\Surveys\SurveyRoster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SurveyPolicy
{
    public function __construct(private SurveyRoster $roster) {}

    public function visibleSurveys(User $user): Builder
    {
        $trainee = $user->trainee()->with('application')->first();
        $programId = $trainee?->application?->training_program_id;
        $query = Survey::query()
            ->whereIn('status', [SurveyStatus::OPEN->value, SurveyStatus::CLOSED->value])
            ->where('opens_at', '<=', now())
            ->whereHas('trainingProgram', fn (Builder $program) => $program->whereNull('archived_at'));

        if ($programId === null || ! $this->roster->eligible($programId, true)->whereKey($trainee->id)->exists()) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('training_program_id', $programId)
            ->withWhereHas('recipients', fn ($recipients) => $this->ownedRecipients($recipients, $user->id, $trainee->id));

        if (! $this->roster->eligible($programId)->whereKey($trainee->id)->exists()) {
            $query->where('include_completed_trainees', true);
        }

        return $query;
    }

    public function recipient(Survey $survey, User $user, bool $lock = false): SurveyRecipient
    {
        $traineeId = $user->trainee?->id;
        abort_unless(
            $traineeId !== null
                && in_array($survey->status, [SurveyStatus::OPEN, SurveyStatus::CLOSED, SurveyStatus::ARCHIVED], true)
                && $survey->trainingProgram->archived_at === null
                && $survey->opens_at !== null
                && $survey->opens_at->lessThanOrEqualTo(now()),
            404,
            __('survey_responses.not_found'),
        );

        $query = $this->ownedRecipients($survey->recipients(), $user->id, $traineeId);
        $recipient = $lock ? $query->lockForUpdate()->first() : $query->first();
        abort_unless(
            $recipient && $this->roster->isEligible($survey, $traineeId),
            404,
            __('survey_responses.not_found'),
        );

        return $recipient;
    }

    private function ownedRecipients(Builder|HasMany $query, int $userId, int $traineeId): Builder|HasMany
    {
        return $query->where('user_id', $userId)
            ->where('trainee_id', $traineeId)
            ->where('participation_status', '!=', SurveyParticipationStatus::EXCLUDED->value)
            ->whereNull('excluded_at');
    }
}

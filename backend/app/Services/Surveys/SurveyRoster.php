<?php

namespace App\Services\Surveys;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserStatus;
use App\Models\Survey;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use Illuminate\Database\Eloquent\Builder;

class SurveyRoster
{
    public function eligible(int $programId, bool $includeCompleted = false): Builder
    {
        $statuses = $includeCompleted
            ? [TraineeStatus::ACTIVE, TraineeStatus::COMPLETED]
            : [TraineeStatus::ACTIVE];

        return Trainee::query()
            ->whereIn('status', $statuses)
            ->whereHas('user', fn (Builder $user) => $user->where('status', UserStatus::ACTIVE))
            ->whereHas('application', function (Builder $application) use ($programId, $includeCompleted): void {
                $application->where('training_program_id', $programId)
                    ->whereNot('status', ApplicationStatus::FIRED);

                if (! $includeCompleted) {
                    $application->whereNot('status', ApplicationStatus::COMPLETED)
                        ->whereHas('trainingProgram', fn (Builder $program) => $program
                            ->where('end_date', '>=', today(TrainingProgram::TIMEZONE)->toDateString()));
                }
            });
    }

    public function forSurvey(Survey $survey): Builder
    {
        return $this->eligible($survey->training_program_id, $survey->include_completed_trainees);
    }

    public function isEligible(Survey $survey, int $traineeId): bool
    {
        return $this->forSurvey($survey)->whereKey($traineeId)->exists();
    }
}

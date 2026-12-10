<?php

namespace App\Services\Surveys;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\TrainingProgramOperation;
use App\Enums\UserStatus;
use App\Exceptions\ProgramLifecycleConflict;
use App\Models\Survey;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Services\Training\ProgramLifecycleGuard;
use App\Services\Training\ProgramWorkspace;
use Illuminate\Database\Eloquent\Builder;

class SurveyRoster
{
    public function denial(TrainingProgram $program, bool $includeCompleted): ?string
    {
        if ($program->archived_at !== null) {
            return 'PROGRAM_ARCHIVED';
        }
        if ($includeCompleted && $program->hasEnded()) {
            return null;
        }

        return app(ProgramLifecycleGuard::class)->denial($program, TrainingProgramOperation::Train);
    }

    public function ensureOperational(TrainingProgram $program, bool $includeCompleted): void
    {
        ProgramWorkspace::verifyOwner($program->id);
        if (($denial = $this->denial($program, $includeCompleted)) !== null) {
            throw new ProgramLifecycleConflict($denial);
        }
    }

    public function eligible(int $programId, bool $includeCompleted = false): Builder
    {
        $statuses = $includeCompleted
            ? [TraineeStatus::ACTIVE, TraineeStatus::COMPLETED]
            : [TraineeStatus::ACTIVE];

        return Trainee::query()
            ->whereIn('status', $statuses)
            ->whereHas('user', fn (Builder $user) => $user->where(fn (Builder $account) => $account
                ->where('status', UserStatus::ACTIVE)
                ->when($includeCompleted, fn (Builder $account) => $account
                    ->orWhere(fn (Builder $alumni) => $alumni->where('status', UserStatus::INACTIVE)
                        ->where('training_completion_program_id', $programId)))))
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

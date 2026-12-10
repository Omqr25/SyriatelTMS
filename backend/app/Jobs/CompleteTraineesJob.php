<?php

namespace App\Jobs;

use App\Enums\SurveyStatus;
use App\Models\Survey;
use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Enums\VacationRequestStatus;
use App\Models\Application;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Models\VacationRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use RuntimeException;

class CompleteTraineesJob implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public TrainingProgram $program) {}

    public function handle(): void
    {
        DB::transaction(function () {
            $program = TrainingProgram::lockForUpdate()->find($this->program->id);
            if (! $program?->isVisible() || ! $program->hasEnded()) {
                return;
            }

            foreach ($program->applications()->needingTrainingCompletion()->select('id')->lazyById() as $application) {
                $this->completeEnrollment($program->id, $application->id);
            }

            VacationRequest::where('status', VacationRequestStatus::PENDING)
                ->whereHas('trainee.application', fn ($query) => $query->where('training_program_id', $program->id))
                ->update(['status' => VacationRequestStatus::EXPIRED]);

            $cutoff = $program->completionAt();
            Survey::where('training_program_id', $program->id)->where('include_completed_trainees', false)->where('status', SurveyStatus::OPEN)
                ->where(fn ($query) => $query->whereNull('closes_at')->orWhere('closes_at', '>', $cutoff))
                ->update(['status' => SurveyStatus::CLOSED, 'closes_at' => $cutoff, 'revision' => DB::raw('revision + 1')]);
            Survey::where('training_program_id', $program->id)->where('include_completed_trainees', false)->where('status', SurveyStatus::OPEN)
                ->update(['status' => SurveyStatus::CLOSED, 'revision' => DB::raw('revision + 1')]);
            Survey::where('training_program_id', $program->id)->where('include_completed_trainees', false)->where('status', SurveyStatus::SCHEDULED)
                ->update(['status' => SurveyStatus::ARCHIVED, 'revision' => DB::raw('revision + 1')]);

            if ($program->completed_on === null) {
                $program->completed_on = $program->completionAt()->toDateString();
                if (! $program->save()) {
                    throw new RuntimeException('Program completion was cancelled.');
                }
            }
        }, 3);
    }

    private function completeEnrollment(int $programId, int $applicationId): void
    {
        // Dismissal takes the trainee lock before the user and application locks.
        $trainee = Trainee::where('application_id', $applicationId)->lockForUpdate()->first();
        if (! $trainee || $trainee->status === TraineeStatus::FIRED || $trainee->fire()->exists()) {
            return;
        }

        $user = $trainee->user()->lockForUpdate()->firstOrFail();
        $application = Application::lockForUpdate()->findOrFail($applicationId);
        if ((int) $application->training_program_id !== $programId
            || $application->status === ApplicationStatus::FIRED
            || $user->status === UserStatus::FIRED) {
            return;
        }

        if ($application->status !== ApplicationStatus::COMPLETED && ! $application->update(['status' => ApplicationStatus::COMPLETED])) {
            throw new RuntimeException('Training application completion was cancelled.');
        }
        if ($trainee->status !== TraineeStatus::COMPLETED && ! $trainee->update(['status' => TraineeStatus::COMPLETED])) {
            throw new RuntimeException('Trainee completion was cancelled.');
        }

        if ($user->roles()->whereIn('role', [UserRole::TRAINING_TEAM, UserRole::TRAINER])->exists()) {
            return;
        }
        if ($user->status === UserStatus::ACTIVE) {
            $user->status = UserStatus::INACTIVE;
            $user->training_completion_program_id = $programId;
            $user->session_version++;
            if (! $user->save()) {
                throw new RuntimeException('Trainee account deactivation was cancelled.');
            }
        }
        Password::deleteToken($user);
        $user->deviceTokens()->delete();
    }
}

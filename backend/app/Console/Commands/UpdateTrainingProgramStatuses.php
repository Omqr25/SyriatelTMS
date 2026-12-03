<?php

namespace App\Console\Commands;

use App\Enums\TrainingProgramStatus;
use App\Enums\VacationRequestStatus;
use App\Jobs\CompleteTraineesJob;
use App\Models\TrainingProgram;
use App\Services\Training\TrainingProgramService;
use Illuminate\Console\Command;
use Throwable;

class UpdateTrainingProgramStatuses extends Command
{
    protected $signature = 'training-programs:update-status';

    protected $description = 'Apply registration window transitions and deactivate trainees in finished programs';

    public function handle(TrainingProgramService $programs): int
    {
        $today = today(TrainingProgram::TIMEZONE)->toDateString();
        $failed = false;
        TrainingProgram::query()->where(function ($q) use ($today) {
            $q->where(fn ($q) => $q->whereNull('archived_at')->whereDate('application_start_date', '<=', $today)
                ->where(fn ($q) => $q->whereNull('registration_has_opened')->orWhere('registration_has_opened', false)))
                ->orWhere(fn ($q) => $q->whereNull('archived_at')->where('status', TrainingProgramStatus::CLOSED)
                    ->whereDate('application_start_date', '<=', $today)->whereDate('application_end_date', '>=', $today))
                ->orWhere(fn ($q) => $q->where('status', TrainingProgramStatus::OPEN)
                    ->where(fn ($q) => $q->whereDate('application_start_date', '>', $today)
                        ->orWhereDate('application_end_date', '<', $today)));
        })->select('id')->eachById(function (TrainingProgram $program) use ($programs, &$failed) {
            try {
                $programs->refreshRegistration($program->id);
            } catch (Throwable $exception) {
                $failed = true;
                report($exception);
                $this->error("Could not reconcile registration for training program {$program->id}.");
            }
        });

        TrainingProgram::whereDate('end_date', '<', $today)
            ->where(function ($q) {
                $q->whereHas('applications', fn ($applications) => $applications->needingTrainingCompletion())
                    ->orWhereHas('applications.trainee.vacationRequests',
                        fn ($leaves) => $leaves->where('status', VacationRequestStatus::PENDING));
            })
            ->eachById(function (TrainingProgram $program) use (&$failed) {
                try {
                    (new CompleteTraineesJob($program))->handle();
                } catch (Throwable $exception) {
                    $failed = true;
                    report($exception);
                    $this->error("Could not complete training program {$program->id}.");
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

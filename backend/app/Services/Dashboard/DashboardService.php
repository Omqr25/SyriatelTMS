<?php

namespace App\Services\Dashboard;

use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Models\Application;
use App\Models\Department;
use App\Models\Interview;
use App\Models\Task;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Task\ProgramService;
use App\Services\Training\TrainingProgramService;
use App\Services\Training\ProgramWorkspace;
use Illuminate\Support\Facades\App;

class DashboardService
{
    /**
     * Create a new class instance.
     */
    public function __construct(
        protected TrainingProgramService $trainingProgramService,
        protected ProgramService $programService,
    ) {}

    public function HR()
    {
        $now = now();
        $today = $now->toDateString();

        // Include recruitment, the registration-to-training gap and ongoing training.
        // Registration status alone does not describe the training cycle.
        $currentPrograms = TrainingProgram::query()
            ->operational()
            ->whereDate('application_start_date', '<=', $today)
            ->select('id');

        $applications = Application::whereIn('training_program_id', $currentPrograms);
        $recentApplicants = (clone $applications)
            ->latest('created_at')->orderByDesc('id')->limit(5)->get();

        $interviews = Interview::whereHas('application', function ($query) use ($currentPrograms) {
            $query->whereIn('training_program_id', $currentPrograms)
                ->where('status', ApplicationStatus::FOR_INTERVIEW);
        })->whereNull('cancelled_at')->where('time', '>=', $now);

        $upcomingInterviews = (clone $interviews)
            ->with(['application', 'trainer.user'])
            ->orderBy('time')->orderBy('id')->limit(5)->get();

        return [
            'statistics' => [
                'total_applicants' => (clone $applications)->count(),
                'trainees' => Trainee::where('status', TraineeStatus::ACTIVE)->count(),
                'interviews' => (clone $interviews)->count(),
                'departments' => Department::count(),
            ],
            'recent_applicants' => $recentApplicants,
            'upcoming_interviews' => $upcomingInterviews,
        ];
    }


    public function trainer(User $user): array
    {
        $trainer = $user->trainer;
        if (! $trainer) {
            return ['trainees_count' => 0, 'tasks_count' => 0];
        }
        $programs = TrainingProgram::operational()->select('id');
        $trainees_count = $trainer->trainees()
            ->where('status', TraineeStatus::ACTIVE)
            ->whereHas('application', fn ($query) => $query->whereIn('training_program_id', $programs))
            ->count();
        $tasks_count = Task::whereHas('milestone.program', fn ($query) => $query
            ->where('trainer_id', $trainer->id)
            ->whereIn('training_program_id', $programs))
            ->count();

        return [
            'trainees_count' => $trainees_count,
            'tasks_count' => $tasks_count,
        ];
    }

    public function trainee(User $user)
    {
        $program = $this->programService->traineePlan($user);
        if (! $program) {
            return [
                'open_tasks_count' => 0,
                'open_tasks' => collect(),
                'assigned_tasks_count' => 0,
                'completed_tasks_count' => 0,
                'in_progress_task' => null,
                'upcoming_deadline_tasks' => collect(),
            ];
        }

        $tasks = $user->trainee->tasks()->where('status', '!=', TaskStatus::DRAFT)
            ->whereHas('milestone', fn ($query) => $query->where('program_id', $program->id));
        $openTasks = (clone $tasks)->whereNotIn('status', [TaskStatus::COMPLETED, TaskStatus::CANCELLED]);
        $assigned_tasks_count = (clone $tasks)->count();
        $completed_tasks_count = (clone $tasks)->where('status',TaskStatus::COMPLETED)->count();
        $in_progress_task = (clone $tasks)->where('status', TaskStatus::IN_PROGRESS)->orderByDesc('updated_at')->first();
        $upcoming_deadline_tasks = (clone $tasks)->where('status', '!=', TaskStatus::COMPLETED)
            ->whereNotNull('deadline')
            ->whereBetween('deadline', [now(), now()->addDays(3),])
            ->orderBy('deadline','asc')
            ->get();

        return [
            'open_tasks_count' => (clone $openTasks)->count(),
            'open_tasks' => $openTasks->orderByRaw('CASE WHEN deadline IS NULL THEN 1 ELSE 0 END')
                ->orderBy('deadline')->orderBy('id')->limit(5)->get(),
            'assigned_tasks_count' => $assigned_tasks_count,
            'completed_tasks_count' => $completed_tasks_count,
            'in_progress_task' => $in_progress_task,
            'upcoming_deadline_tasks' => $upcoming_deadline_tasks ,
        ];
    }

    public function generateTrainingCycleReport()
    {
        $training_program = ProgramWorkspace::selected() ?? $this->trainingProgramService->currentTrainingProgram() ?? $this->trainingProgramService->openProgram();
        if (!$training_program) {
            throw new ErrorException(__('reports.no_program'), \App\Helpers\ApiCode::NOT_FOUND);
        }
        $applications = Application::where('training_program_id', $training_program->id);
        $totalApplications = (clone $applications)->count();
        $acceptedApplications = (clone $applications)
            ->whereIn('status', [ApplicationStatus::ACCEPTED, ApplicationStatus::ACTIVE, ApplicationStatus::COMPLETED, ApplicationStatus::FIRED])->count();

        $rejectedApplications = (clone $applications)
            ->where('status',ApplicationStatus::REJECTED)
            ->count();

        $trainees = Trainee::query()
            ->whereHas('application', function ($query) use ($training_program) {
                $query->where('training_program_id', $training_program->id);
            });

        $participatingTrainees = (clone $trainees)
            ->where('status', ApplicationStatus::ACTIVE->value)
            ->count();

        $completedTrainees = (clone $trainees)
            ->where('status', ApplicationStatus::COMPLETED->value)
            ->count();

        $firedTrainees = (clone $trainees)
            ->where('status',ApplicationStatus::FIRED->value)
            ->count();

        $departmentCount = Department::count();

        $activeSupervisors = User::query()
            ->where('status', UserStatus::ACTIVE->value)
            ->whereHas('roles', function ($query) {
        $query->where('role', UserRole::TRAINER->value);})
        ->count();

        return [
            'generated_at' => now()->toDateTimeString(),
            'training_program' => [
                'id' => $training_program->id,
                'name' => $training_program->name,
            ],
            'total_applications' => $totalApplications,
            'accepted_applications' => $acceptedApplications,
            'rejected_applications' => $rejectedApplications,
            'participating_trainees' => $participatingTrainees,
            'completed_trainees' => $completedTrainees,
            'fired_trainees' =>$firedTrainees,
            'total_departments' => $departmentCount,
            'active_supervisor_accounts' => $activeSupervisors,
        ];
    }


}

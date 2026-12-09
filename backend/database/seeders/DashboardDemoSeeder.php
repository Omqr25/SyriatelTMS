<?php

namespace Database\Seeders;

use App\Enums\ApplicationStatus;
use App\Enums\TaskStatus;
use App\Enums\TraineeStatus;
use App\Enums\TrainingProgramStatus;
use App\Enums\UserRole;
use App\Models\Absence;
use App\Models\Application;
use App\Models\Department;
use App\Models\Evaluation;
use App\Models\Interview;
use App\Models\Milestone;
use App\Models\Program;
use App\Models\Role;
use App\Models\Task;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DashboardDemoSeeder extends Seeder
{
    use WithoutModelEvents;

    private const HR_EMAIL = 'dashboard-demo-hr@example.test';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Dashboard demo data can only be seeded in local and testing environments.');
        }

        DB::transaction(function () {
            if (User::where('email', self::HR_EMAIL)->exists()) {
                $this->command?->info('Dashboard demo data is already present.');

                return;
            }

            $this->createUser('Dashboard Demo HR', self::HR_EMAIL, UserRole::TRAINING_TEAM);
            $trainers = [];
            foreach (['Network Operations', 'Software Engineering', 'Customer Experience'] as $index => $name) {
                $department = Department::factory()->create(['name' => "[Demo] {$name}"]);
                $user = $this->createUser('Demo Supervisor '.($index + 1), "dashboard-demo-supervisor-{$index}@example.test", UserRole::TRAINER);
                $trainers[] = Trainer::factory()->forUser($user)->forDepartment($department)->create();
            }

            $today = now(TrainingProgram::TIMEZONE)->toImmutable()->startOfDay();
            $cohorts = [
                ['Network Engineering', -430, -405, -395, -320, 26, 10],
                ['Software Engineering', -155, -133, -120, -45, 32, 13],
                ['Telecom Operations', -70, -48, -32, 42, 37, 16],
                ['Customer Experience', -24, -10, 12, 86, 21, 0],
                ['Data Analytics', -8, 15, 33, 108, 13, 0],
                ['Cloud Infrastructure', 18, 38, 51, 125, 0, 0],
            ];

            foreach ($cohorts as [$name, $registration, $close, $start, $end, $applications, $enrollments]) {
                $cohort = TrainingProgram::factory()->create([
                    'name' => "[Demo] {$name}",
                    'description' => 'Fictional data for the local HR dashboard.',
                    'application_start_date' => $today->addDays($registration),
                    'application_end_date' => $today->addDays($close),
                    'start_date' => $today->addDays($start),
                    'end_date' => $today->addDays($end),
                    'status' => $registration <= 0 && $close >= 0 ? TrainingProgramStatus::OPEN : TrainingProgramStatus::CLOSED,
                    'registration_has_opened' => $registration <= 0,
                    'completed_on' => $end < 0 ? $today->addDays($end + 1) : null,
                ]);

                for ($index = 0; $index < $applications; $index++) {
                    $trainer = $trainers[$index % count($trainers)];
                    $enrolled = $index < $enrollments;
                    $status = match (true) {
                        $enrolled && $end < 0 && $index % 7 === 0 => ApplicationStatus::FIRED,
                        $enrolled && $end < 0 => ApplicationStatus::COMPLETED,
                        $enrolled => ApplicationStatus::ACTIVE,
                        $close >= 0 => ApplicationStatus::PENDING,
                        $start > 0 && $index % 3 === 0 => ApplicationStatus::FOR_INTERVIEW,
                        $start > 0 && $index % 3 === 1 => ApplicationStatus::QUALIFIED,
                        default => ApplicationStatus::REJECTED,
                    };
                    $submitted = $today->addDays(min(0, $registration + $index % ($close - $registration + 1)));
                    $email = "dashboard-demo-{$cohort->id}-{$index}@example.test";
                    $application = Application::factory()->forProgram($cohort)->create([
                        'email' => $email,
                        'status' => $status,
                        'created_at' => $submitted,
                    ]);

                    if ($enrolled || $status === ApplicationStatus::FOR_INTERVIEW) {
                        Interview::factory()->create([
                            'application_id' => $application->id,
                            'trainer_id' => $trainer->id,
                            'time' => $today->addDays($close + 1 + intdiv($index, 12))->setHour(9 + $index % 4),
                            'evaluation' => $enrolled ? 70 + $index % 25 : null,
                            'interview_note' => null,
                        ]);
                    }

                    if ($enrolled) {
                        $user = $this->createUser($application->full_name, $email, UserRole::TRAINEE);
                        $trainee = Trainee::factory()->create([
                            'user_id' => $user->id,
                            'application_id' => $application->id,
                            'department_id' => $trainer->department_id,
                            'trainer_id' => $trainer->id,
                            'status' => TraineeStatus::from($status->value),
                        ]);
                        if ($index % 4 !== 0) {
                            Evaluation::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainer->id, 'score' => 68 + $index % 30]);
                        }
                        if ($index % 3 === 0) {
                            Absence::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainer->id, 'date' => $today->addDays($start + 8)]);
                        }
                    }
                }

                if ($enrollments > 0) {
                    $this->seedTasks($cohort, $trainers, $end < 0);
                }
            }
        });
    }

    private function createUser(string $name, string $email, UserRole $role): User
    {
        $user = User::factory()->create(['name' => $name, 'email' => $email]);
        $user->roles()->attach(Role::firstOrCreate(['role' => $role->value]));

        return $user;
    }

    private function seedTasks(TrainingProgram $cohort, array $trainers, bool $completed): void
    {
        foreach ($trainers as $trainer) {
            $plan = Program::factory()->create([
                'training_program_id' => $cohort->id,
                'department_id' => $trainer->department_id,
                'trainer_id' => $trainer->id,
            ]);
            $milestone = Milestone::factory()->create(['program_id' => $plan->id]);
            foreach (['Orientation', 'Practical exercise', 'Final project'] as $index => $name) {
                Task::factory()->create([
                    'name' => $name,
                    'milestone_id' => $milestone->id,
                    'deadline' => $cohort->start_date->copy()->addDays(7 + $index * 18),
                    'status' => $completed ? TaskStatus::COMPLETED : [TaskStatus::COMPLETED, TaskStatus::IN_PROGRESS, TaskStatus::PENDING][$index],
                ]);
            }
        }
    }
}

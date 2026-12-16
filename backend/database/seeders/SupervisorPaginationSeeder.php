<?php

namespace Database\Seeders;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Models\Application;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Training\CurrentProgramRecords;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SupervisorPaginationSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('This demo seeder requires a local or testing environment.');
        }

        DB::transaction(function () {
            $trainer = Trainer::current()->whereRelation('user', 'email', 'dashboard-demo-supervisor-2@example.test')
                ->lockForUpdate()->first();
            if (! $trainer) {
                throw new RuntimeException('Demo Supervisor 3 must exist and be active.');
            }

            $program = CurrentProgramRecords::programs()
                ->where('start_date', '<=', today(TrainingProgram::TIMEZONE)->toDateString())
                ->whereHas('enrollments', fn ($query) => $query->where('trainer_id', $trainer->id))
                ->latest('start_date')->first();
            if (! $program) {
                throw new RuntimeException('Demo Supervisor 3 needs an enrollment in an ongoing program.');
            }

            $role = Role::firstOrCreate(['role' => UserRole::TRAINEE->value]);
            for ($i = 1; $i <= 20; $i++) {
                $email = "pagination-{$program->id}-{$i}@example.test";
                if (User::where('email', $email)->exists()) {
                    continue;
                }

                $user = User::factory()->create([
                    'name' => sprintf('Demo Trainee %02d', $i),
                    'email' => $email,
                    'phone_number' => fake()->unique()->numerify('09########'),
                ]);
                $user->roles()->attach($role);
                $application = Application::factory()->create([
                    'training_program_id' => $program->id,
                    'full_name' => $user->name,
                    'email' => $email,
                    'phone_number' => $user->phone_number,
                    'status' => ApplicationStatus::ACTIVE,
                ]);
                $trainer->trainees()->create([
                    'application_id' => $application->id,
                    'department_id' => $trainer->department_id,
                    'user_id' => $user->id,
                    'status' => TraineeStatus::ACTIVE,
                ]);
            }
        });
    }
}

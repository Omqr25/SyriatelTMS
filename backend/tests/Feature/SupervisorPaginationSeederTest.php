<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Department;
use App\Models\Role;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Database\Seeders\SupervisorPaginationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupervisorPaginationSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_reseeding_preserves_three_pages_of_current_trainees(): void
    {
        config(['jwt.secret' => str_repeat('test-secret-', 8), 'app.key' => str_repeat('a', 32)]);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $user = User::factory()->create(['email' => 'dashboard-demo-supervisor-2@example.test']);
        $trainer = Trainer::factory()->forUser($user)->forDepartment(Department::factory()->create())->create();
        $program = TrainingProgram::factory()->create(['start_date' => now()->subDay(), 'end_date' => now()->addWeek()]);
        Trainee::factory()->count(5)->create(fn () => [
            'trainer_id' => $trainer->id,
            'department_id' => $trainer->department_id,
            'user_id' => User::factory()->create()->id,
            'application_id' => Application::factory()->create(['training_program_id' => $program->id])->id,
        ]);

        $this->seed(SupervisorPaginationSeeder::class);
        $this->seed(SupervisorPaginationSeeder::class);
        $url = "/api/v1/hr/current/trainees?trainer_id={$trainer->id}&status=active&limit=10";
        foreach ([1 => 10, 2 => 10, 3 => 5] as $page => $count) {
            $this->getJson("$url&page=$page")->assertOk()->assertJsonCount($count, 'data')
                ->assertJsonPath('meta.total_pages', 3)->assertJsonPath('meta.total', 25);
        }
    }
}

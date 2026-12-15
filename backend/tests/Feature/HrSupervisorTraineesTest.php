<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Department;
use App\Models\Role;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrSupervisorTraineesTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_can_page_through_assignments_across_programs_and_see_reassignments(): void
    {
        config(['jwt.secret' => str_repeat('test-secret-', 8), 'app.key' => str_repeat('a', 32)]);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->forUser(User::factory()->create())->forDepartment($department)->create();
        $other = Trainer::factory()->forUser(User::factory()->create())->forDepartment($department)->create();
        $url = "/api/v1/trainer/{$trainer->id}/trainees";

        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $this->actingAs($trainer->user, 'api')->getJson($url)->assertForbidden();
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api')->getJson($url)->assertOk()->assertJsonPath('data.trainees', []);
        $this->getJson("$url?page=0")->assertUnprocessable();

        $program = TrainingProgram::factory()->create();
        $previous = TrainingProgram::factory()->create(['archived_at' => now()]);
        foreach (range(1, 11) as $index) {
            $trainee = Trainee::factory()->create([
                'user_id' => User::factory()->create()->id,
                'department_id' => $department->id,
                'trainer_id' => $trainer->id,
                'status' => $index === 11 ? 'completed' : 'active',
                'application_id' => Application::factory()->create([
                    'training_program_id' => $index === 11 ? $previous->id : $program->id,
                ])->id,
            ]);
        }

        $this->getJson($url)->assertOk()->assertJsonCount(10, 'data.trainees')
            ->assertJsonPath('data.last_page', 2)->assertJsonPath('data.total', 11)
            ->assertJsonPath('data.trainees.0.name', $trainee->user->name)
            ->assertJsonPath('data.trainees.0.program', $previous->name)
            ->assertJsonPath('data.trainees.0.status', 'completed');
        $this->getJson("$url?page=2")->assertOk()->assertJsonCount(1, 'data.trainees');

        $trainee->update(['trainer_id' => $other->id]);
        $this->getJson($url)->assertJsonPath('data.last_page', 1)->assertJsonPath('data.total', 10)
            ->assertJsonMissing(['id' => $trainee->id]);
        $this->getJson("/api/v1/trainer/{$other->id}/trainees")->assertJsonPath('data.trainees.0.id', $trainee->id);
        $trainer->current_profile = null;
        $trainer->save();
        $this->getJson($url)->assertNotFound();
    }
}

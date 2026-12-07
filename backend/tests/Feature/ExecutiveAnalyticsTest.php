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

class ExecutiveAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_has_executive_analytics_without_additional_credentials(): void
    {
        $base = '/api/v1/dashboard/hr/executive';
        $this->getJson("$base/overview")->assertUnauthorized();

        $first = $this->program('First program', '2024-04-01');
        $second = $this->program('Second program', '2024-05-01');
        $draft = $this->program('Unpublished program', '2024-05-15');
        $draft->forceFill(['drafted_at' => now()])->save();
        $department = Department::factory()->create();
        $supervisor = User::factory()->create();
        $supervisor->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $assignedTrainer = Trainer::factory()->forUser($supervisor)->forDepartment($department)->create();
        $otherTrainer = Trainer::factory()->forUser(User::factory()->create())->forDepartment($department)->create();
        foreach ([[$first, $assignedTrainer], [$second, $otherTrainer]] as [$program, $trainer]) {
            $applicant = Application::factory()->forProgram($program)->accepted()->create();
            Trainee::factory()->create([
                'user_id' => User::factory()->create()->id,
                'application_id' => $applicant->id,
                'department_id' => $department->id,
                'trainer_id' => $trainer->id,
                'status' => 'completed',
            ]);
        }

        $this->actingAs($supervisor, 'api');
        $this->getJson("$base/options")->assertForbidden();
        $this->getJson("$base/overview")->assertForbidden();
        $this->getJson("$base/departments/{$department->id}")->assertForbidden();

        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $this->getJson("$base/options")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("$base/overview")->assertOk()
            ->assertJsonPath('data.statistics.applicants', 2)
            ->assertJsonPath('data.statistics.enrolled', 2)
            ->assertJsonPath('data.departments.0.enrolled', 2)
            ->assertJsonCount(2, 'data.timeline.data');
        $this->getJson("$base/overview?program_id={$first->id}")->assertOk()
            ->assertJsonPath('data.statistics.applicants', 1)
            ->assertJsonPath('data.timeline.data.0.name', 'First program');
        $this->getJson("$base/departments/{$department->id}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("$base/departments/{$department->id}?program_id={$first->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assignedTrainer->id)
            ->assertJsonMissingPath('data.0.email');
        $this->getJson("$base/overview?program_id={$draft->id}")->assertNotFound();
        $this->getJson("$base/departments/{$department->id}?program_id={$draft->id}")->assertNotFound();
        $this->postJson("$base/overview")->assertMethodNotAllowed();
    }

    public function test_register_and_timeline_pagination_do_not_change_portfolio_totals(): void
    {
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        TrainingProgram::factory()->count(21)->create([
            'application_start_date' => '2024-01-01', 'application_end_date' => '2024-03-01',
            'start_date' => '2024-03-04', 'end_date' => '2024-06-01',
        ]);

        $this->getJson('/api/v1/dashboard/hr/overview?page=3&timeline_page=1')->assertOk()
            ->assertJsonPath('data.statistics.programs', 21)->assertJsonCount(1, 'data.programs.data')
            ->assertJsonCount(20, 'data.timeline.data')->assertJsonPath('data.timeline.data.0.registration_start', '2024-01-01');
        $this->getJson('/api/v1/dashboard/hr/overview?page=1&timeline_page=2')->assertOk()
            ->assertJsonPath('data.statistics.programs', 21)->assertJsonCount(10, 'data.programs.data')
            ->assertJsonCount(1, 'data.timeline.data');
    }

    private function program(string $name, string $start): TrainingProgram
    {
        return TrainingProgram::factory()->create([
            'name' => $name,
            'application_start_date' => '2024-01-01',
            'application_end_date' => '2024-03-01',
            'start_date' => $start,
            'end_date' => '2024-06-01',
        ]);
    }
}

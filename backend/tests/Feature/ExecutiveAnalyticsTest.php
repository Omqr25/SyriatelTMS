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

    public function test_grants_are_read_only_and_scope_every_analytics_endpoint(): void
    {
        $manager = User::factory()->create();
        $manager->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $this->actingAs($manager, 'api');
        $base = '/api/v1/dashboard/executive';
        $this->getJson("$base/access")->assertOk()->assertJsonPath('data.allowed', false);
        $this->getJson("$base/overview")->assertForbidden();

        $authorized = $this->program('Assigned program', '2024-04-01');
        $restricted = $this->program('Private program', '2024-05-01');
        $department = Department::factory()->create();
        $assignedTrainer = Trainer::factory()->forUser($manager)->forDepartment($department)->create();
        $otherTrainer = Trainer::factory()->forUser(User::factory()->create())->forDepartment($department)->create();
        foreach ([[$authorized, $assignedTrainer], [$restricted, $otherTrainer]] as [$program, $trainer]) {
            $applicant = Application::factory()->forProgram($program)->accepted()->create();
            Trainee::factory()->create([
                'user_id' => User::factory()->create()->id,
                'application_id' => $applicant->id,
                'department_id' => $department->id,
                'trainer_id' => $trainer->id,
                'status' => 'completed',
            ]);
        }

        config(['executive-analytics.grants' => [$manager->id => [$authorized->id]]]);
        $this->getJson("$base/access")->assertOk()->assertJsonPath('data.allowed', true);
        $this->getJson("$base/options")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $authorized->id);
        $this->getJson("$base/overview")->assertOk()
            ->assertJsonPath('data.statistics.applicants', 1)
            ->assertJsonPath('data.statistics.enrolled', 1)
            ->assertJsonPath('data.departments.0.enrolled', 1)
            ->assertJsonPath('data.timeline.data.0.name', 'Assigned program')
            ->assertJsonMissing(['name' => 'Private program']);
        $this->getJson("$base/programs/{$authorized->id}")->assertOk()->assertJsonPath('data.certificates.ready', 1);
        $this->getJson("$base/departments/{$department->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assignedTrainer->id)
            ->assertJsonMissingPath('data.0.email');
        $this->getJson("$base/programs/{$restricted->id}")->assertNotFound();
        $this->getJson("$base/overview?program_id={$restricted->id}")->assertNotFound();
        $this->getJson("$base/departments/{$department->id}?program_id={$restricted->id}")->assertNotFound();
        $this->getJson('/api/v1/dashboard/hr/overview')->assertForbidden();
        $this->getJson('/api/v1/reports/training_cycle')->assertForbidden();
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

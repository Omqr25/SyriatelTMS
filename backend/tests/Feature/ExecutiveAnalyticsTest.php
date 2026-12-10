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

    public function test_administrative_report_shares_program_scope_with_supervisor_allocation(): void
    {
        $base = '/api/v1/dashboard/hr/analytics';
        $this->getJson($base)->assertUnauthorized();

        $first = $this->program('Completed program', '2024-04-01');
        $second = $this->program('Second program', '2024-05-01');
        $draft = $this->program('Draft program', '2024-05-15');
        $draft->forceFill(['drafted_at' => now()])->save();
        $department = Department::factory()->create();
        $supervisor = User::factory()->create();
        $supervisor->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $trainer = Trainer::factory()->forUser($supervisor)->forDepartment($department)->create();
        $applicant = Application::factory()->forProgram($first)->accepted()->create();
        $trainee = Trainee::factory()->create([
            'user_id' => User::factory()->create()->id, 'application_id' => $applicant->id,
            'department_id' => $department->id, 'trainer_id' => $trainer->id, 'status' => 'completed',
        ]);
        $otherDepartment = Department::factory()->create();
        $otherSupervisor = User::factory()->create();
        $otherTrainer = Trainer::factory()->forUser($otherSupervisor)->forDepartment($otherDepartment)->create();
        $secondApplicant = Application::factory()->forProgram($second)->accepted()->create();
        Trainee::factory()->create([
            'user_id' => User::factory()->create()->id, 'application_id' => $secondApplicant->id,
            'department_id' => $otherDepartment->id, 'trainer_id' => $otherTrainer->id, 'status' => 'inactive',
        ]);
        Application::factory()->forProgram($draft)->create();

        $this->actingAs($supervisor, 'api');
        $this->getJson($base)->assertForbidden();
        $this->getJson("$base/options")->assertForbidden();
        $this->getJson("$base/supervisors")->assertForbidden();

        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $this->getJson("$base/options")->assertOk()
            ->assertJsonFragment(['id' => $draft->id, 'is_draft' => true]);
        $this->getJson($base)->assertOk()
            ->assertJsonPath('data.program_status.completed', 2)
            ->assertJsonPath('data.statistics.applicants', 2)
            ->assertJsonPath('data.statistics.completion.percent', 50)
            ->assertJsonCount(2, 'data.timeline.data');
        $this->getJson("$base?program_id={$first->id}")->assertOk()
            ->assertJsonPath('data.program.id', $first->id)
            ->assertJsonMissingPath('data.statistics.accepted_without_enrollment')
            ->assertJsonPath('data.statistics.enrolled', 1)
            ->assertJsonPath('data.departments.0.completed', 1)
            ->assertJsonPath('data.timeline.data.0.enrollments', 1);
        $this->getJson("$base?program_id={$draft->id}")->assertOk()
            ->assertJsonPath('data.program.is_draft', true)
            ->assertJsonPath('data.certificates', null);
        $this->getJson("$base/supervisors")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $otherTrainer->id, 'name' => $otherSupervisor->name, 'inactive' => 1]);
        $this->getJson("$base/supervisors?program_id={$first->id}&department={$department->id}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $trainer->id)
            ->assertJsonMissingPath('data.0.email');
        $this->getJson("$base/supervisors?program_id={$second->id}&department={$department->id}")->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson("$base?program_id=0")->assertUnprocessable();
        $this->getJson("$base?program_id=999999")->assertNotFound();

        $trainee->update(['status' => 'fired']);
        $this->getJson("$base?program_id={$first->id}")->assertOk()
            ->assertJsonPath('data.statistics.completed_trainees', 0)
            ->assertJsonPath('data.departments.0.dismissed', 1);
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

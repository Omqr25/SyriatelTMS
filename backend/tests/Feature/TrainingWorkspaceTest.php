<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TrainingWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function program(string $start, string $end): TrainingProgram
    {
        return TrainingProgram::factory()->create([
            'application_start_date' => Carbon::parse($start)->subDays(20),
            'application_end_date' => Carbon::parse($start)->subDays(2),
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'Closed',
        ]);
    }

    private function hr(): void
    {
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
    }

    public function test_overviews_preserve_historical_counts_and_keep_empty_programs_independent(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12'));
        $old = $this->program('2030-01-01', '2030-03-01');
        $other = $this->program('2029-01-01', '2029-03-01');
        $current = $this->program('2030-07-01', '2030-09-01');
        $applicant = Application::factory()->forProgram($old)->accepted()->create();
        Application::factory()->forProgram($other)->create(['status' => 'pending']);
        $this->getJson('/api/v1/dashboard/hr/overview')->assertUnauthorized();
        $this->hr();

        $this->getJson('/api/v1/dashboard/hr/overview')->assertOk()
            ->assertJsonPath('data.statistics.applicants', 2)
            ->assertJsonPath('data.statistics.accepted', 1)
            ->assertJsonPath('data.statistics.completed_programs', 2);
        $this->getJson('/api/v1/dashboard/hr/overview?year=2029')->assertOk()
            ->assertJsonPath('data.statistics.applicants', 1);
        $this->getJson('/api/v1/dashboard/hr/programs/'.$current->id)->assertOk()
            ->assertJsonPath('data.statistics.applicants', 0)
            ->assertJsonPath('data.statistics.survey_participation.percent', null);
        $this->getJson('/api/v1/dashboard/hr/programs/'.$old->id.'/history/applicants')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $applicant->id);
    }

    public function test_completed_and_mismatched_programs_reject_direct_recruitment_writes(): void
    {
        Queue::fake();
        $this->travelTo(Carbon::parse('2030-07-12'));
        $old = $this->program('2030-01-01', '2030-03-01');
        $active = $this->program('2030-07-01', '2030-09-01');
        $applicant = Application::factory()->forProgram($old)->create(['status' => 'pending']);
        $current = Application::factory()->forProgram($active)->create(['status' => 'pending']);
        $this->hr();
        $this->getJson('/api/v1/application/acceptOrRejectApplicant/'.$applicant->id.'/rejected')
            ->assertConflict()->assertJsonPath('code', 'PROGRAM_COMPLETED');
        $this->deleteJson('/api/v1/application/'.$current->id, [], ['X-Training-Program' => (string) $old->id])
            ->assertConflict()->assertJsonPath('code', 'PROGRAM_CONTEXT_MISMATCH');
        $this->assertDatabaseHas('applications', ['id' => $applicant->id, 'status' => 'pending']);
        $this->assertDatabaseHas('applications', ['id' => $current->id, 'status' => 'pending']);
    }
}

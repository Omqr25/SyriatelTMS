<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Models\{Application, Department, Interview, Role, Trainee, Trainer, TrainingProgram, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $this->trainer = Trainer::factory()
            ->forUser(User::factory()->create())
            ->forDepartment(Department::factory()->create())
            ->create();
    }

    private function program(array $overrides = []): TrainingProgram
    {
        return TrainingProgram::factory()->create($overrides + [
            'status' => 'Closed',
            'application_start_date' => today()->subDays(20),
            'application_end_date' => today()->subDays(10),
            'start_date' => today()->subDay(),
            'end_date' => today()->addDays(20),
        ]);
    }

    private function application(TrainingProgram $program, ApplicationStatus $status): Application
    {
        return Application::factory()->forProgram($program)->create(['status' => $status]);
    }

    private function interview(TrainingProgram $program, ApplicationStatus $status, $time): Interview
    {
        return Interview::factory()->create([
            'application_id' => $this->application($program, $status)->id,
            'trainer_id' => $this->trainer->id,
            'time' => $time,
        ]);
    }

    private function enroll(TrainingProgram $program, string $status): void
    {
        Trainee::factory()->create([
            'application_id' => $this->application($program, ApplicationStatus::from($status))->id,
            'user_id' => User::factory()->create()->id,
            'trainer_id' => $this->trainer->id,
            'department_id' => $this->trainer->department_id,
            'status' => $status,
        ]);
    }

    public function test_dashboard_uses_current_cycles_even_after_registration_closes(): void
    {
        $current = $this->program();
        $gap = $this->program(['start_date' => today()->addDays(2)]);
        $past = $this->program(['start_date' => today()->subDays(8), 'end_date' => today()->subDay()]);
        $archived = $this->program(['archived_at' => now()]);
        $future = $this->program([
            'application_start_date' => today()->addDays(2),
            'application_end_date' => today()->addDays(3),
            'start_date' => today()->addDays(4),
        ]);
        $this->enroll($current, 'active');
        $this->enroll($current, 'completed');
        $this->enroll($current, 'fired');
        $this->enroll($past, 'active');
        $this->application($archived, ApplicationStatus::PENDING);
        $this->application($future, ApplicationStatus::PENDING);
        $this->application($gap, ApplicationStatus::PENDING);

        $expected = [];
        foreach (range(6, 1) as $day) {
            $interview = $this->interview($current, ApplicationStatus::FOR_INTERVIEW, now()->addDays($day));
            array_unshift($expected, $interview->id);
        }
        $this->interview($current, ApplicationStatus::FOR_INTERVIEW, now()->subDay());
        $this->interview($current, ApplicationStatus::INTERVIEWED, now()->addDay());
        $this->interview($archived, ApplicationStatus::FOR_INTERVIEW, now()->addDay());

        $response = $this->getJson('/api/v1/dashboard/hr')->assertOk()
            ->assertJsonPath('data.statistics.total_applicants', 12)
            ->assertJsonPath('data.statistics.trainees', 2)
            ->assertJsonPath('data.statistics.interviews', 6)
            ->assertJsonPath('data.statistics.departments', Department::count())
            ->assertJsonCount(5, 'data.recent_applicants')
            ->assertJsonCount(5, 'data.upcoming_interviews');
        $this->assertSame(array_slice($expected, 0, 5), array_column($response->json('data.upcoming_interviews'), 'id'));
        $this->assertSame(
            Application::whereIn('training_program_id', [$current->id, $gap->id])->latest('created_at')->orderByDesc('id')->limit(5)->pluck('id')->all(),
            array_column($response->json('data.recent_applicants'), 'id')
        );

        $this->getJson('/api/v1/trainee')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_empty_dashboard_returns_zero_counts_and_empty_lists(): void
    {
        $this->getJson('/api/v1/dashboard/hr')->assertOk()
            ->assertJsonPath('data.statistics.total_applicants', 0)
            ->assertJsonPath('data.statistics.trainees', 0)
            ->assertJsonPath('data.statistics.interviews', 0)
            ->assertJsonPath('data.statistics.departments', Department::count())
            ->assertJsonPath('data.recent_applicants', [])
            ->assertJsonPath('data.upcoming_interviews', []);
    }
}

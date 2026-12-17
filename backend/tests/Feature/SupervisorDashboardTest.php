<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Application;
use App\Models\Department;
use App\Models\Milestone;
use App\Models\Program;
use App\Models\Task;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AttendanceFixtures;
use Tests\TestCase;

class SupervisorDashboardTest extends TestCase
{
    use AttendanceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8), 'app.key' => str_repeat('a', 32)]);
    }

    public function test_counts_follow_supervisor_across_operational_programs_and_refresh(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12', TrainingProgram::TIMEZONE));
        $user = $this->attendanceUser(UserRole::TRAINER);
        $trainer = Trainer::factory()->for($user)->for(Department::factory())->create();
        $other = Trainer::factory()->for(User::factory())->for(Department::factory())->create();
        $dates = ['application_start_date' => '2030-06-01', 'application_end_date' => '2030-06-10',
            'start_date' => '2030-07-01', 'end_date' => '2030-08-01'];
        foreach ([
            [[], $trainer], [['start_date' => '2030-07-05'], $other],
            [['start_date' => '2030-07-20'], $trainer],
            [['end_date' => '2030-07-11'], $trainer],
            [['completed_on' => '2030-07-12'], $trainer],
            [['drafted_at' => now()], $trainer], [['archived_at' => now()], $trainer],
        ] as [$overrides, $owner]) {
            $cycle = TrainingProgram::factory()->create(array_replace($dates, $overrides));
            $application = Application::factory()->forProgram($cycle)->create();
            Trainee::factory()->for(User::factory())->for($application)->for($owner, 'trainer')
                ->create(['department_id' => $owner->department_id]);
            $plan = Program::factory()->create(['trainer_id' => $owner->id,
                'department_id' => $owner->department_id, 'training_program_id' => $cycle->id]);
            $milestone = Milestone::factory()->for($plan)->create();
            Task::factory()->for($milestone)->create();
        }
        $this->actingAs($user, 'api')->getJson('/api/v1/dashboard/trainer')
            ->assertOk()->assertJsonPath('data.trainees_count', 2)->assertJsonPath('data.tasks_count', 2);
        $plan = Program::where('trainer_id', $trainer->id)->first();
        Task::factory()->for($plan->milestones()->first())->create();
        $this->getJson('/api/v1/dashboard/trainer')
            ->assertOk()->assertJsonPath('data.tasks_count', 3);
    }

    public function test_missing_profile_returns_zero_and_other_roles_are_denied(): void
    {
        $this->actingAs($this->attendanceUser(UserRole::TRAINER), 'api')
            ->getJson('/api/v1/dashboard/trainer')->assertOk()
            ->assertJsonPath('data.trainees_count', 0)->assertJsonPath('data.tasks_count', 0);
        $this->actingAs($this->attendanceUser(UserRole::TRAINEE), 'api')
            ->getJson('/api/v1/dashboard/trainer')->assertForbidden();
    }
}

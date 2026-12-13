<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Exceptions\ErrorException;
use App\Jobs\DeliverInboxPush;
use App\Mail\ApplicationDecisionMail;
use App\Models\Application;
use App\Models\Department;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Training\ApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ApplicationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        Mail::fake();
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
    }

    public function test_final_states_cannot_be_rejected_or_accepted_again(): void
    {
        foreach (
            ['accepted', 'active', 'completed', 'fired', 'rejected'] as $status
        ) {
            $application = Application::factory()->forProgram($this->registrationClosedProgram())->create([
                'status' => $status,
            ]);
            foreach (['accepted', 'rejected'] as $decision) {
                $this->getJson(
                    "/api/v1/application/acceptOrRejectApplicant/{$application->id}/{$decision}",
                )->assertStatus(400);
                $this->assertSame(
                    $status,
                    $application->fresh()->status->value,
                );
            }
        }
        Mail::assertNothingQueued();
    }

    public function test_acceptance_requires_an_interview_and_queues_the_decision(): void
    {
        $application = Application::factory()->forProgram($this->registrationClosedProgram())->create([
            'status' => 'qualified',
        ]);
        $this->getJson(
            "/api/v1/application/acceptOrRejectApplicant/{$application->id}/accepted",
        )->assertStatus(400);
        $application->update(['status' => 'interviewed']);
        $this->getJson(
            "/api/v1/application/acceptOrRejectApplicant/{$application->id}/accepted",
        )->assertOk();
        $this->assertSame(
            ApplicationStatus::ACCEPTED,
            $application->fresh()->status,
        );
        Mail::assertQueued(
            ApplicationDecisionMail::class,
            fn ($mail) => $mail->accepted,
        );
        Mail::assertNothingSent();
    }

    public function test_recruitment_states_can_be_rejected_but_arbitrary_decisions_are_invalid(): void
    {
        foreach (
            ['pending', 'assigned', 'qualified', 'for interview', 'interviewed'] as $status
        ) {
            $application = Application::factory()->forProgram($this->registrationClosedProgram())->create([
                'status' => $status,
            ]);
            $this->getJson(
                "/api/v1/application/acceptOrRejectApplicant/{$application->id}/active",
            )->assertStatus(400);
            $this->getJson(
                "/api/v1/application/acceptOrRejectApplicant/{$application->id}/rejected",
            )->assertOk();
            $this->assertSame(
                ApplicationStatus::REJECTED,
                $application->fresh()->status,
            );
        }
        Mail::assertQueuedCount(5);
    }

    public function test_only_pending_applications_can_be_assigned_and_only_qualified_can_be_scheduled(): void
    {
        $service = app(ApplicationService::class);
        foreach (ApplicationStatus::cases() as $status) {
            $application = Application::factory()->forProgram($this->registrationClosedProgram())->create([
                'status' => $status,
            ]);
            if ($status !== ApplicationStatus::PENDING) {
                try {
                    $service->assignApplication($application->id, 0);
                    $this->fail('Invalid assignment was permitted');
                } catch (ErrorException $error) {
                    $this->assertSame(400, $error->errorCode);
                }
            }
            if ($status !== ApplicationStatus::QUALIFIED) {
                try {
                    $service->scheduleInterview($application->id, []);
                    $this->fail('Invalid interview was permitted');
                } catch (ErrorException $error) {
                    $this->assertSame(400, $error->errorCode);
                }
            }
            $this->assertSame($status, $application->fresh()->status);
        }
    }

    public function test_activation_without_assignment_returns_a_client_error_instead_of_crashing(): void
    {
        $application = Application::factory()->forProgram($this->registrationClosedProgram())->create(['status' => 'accepted']);
        $this->getJson(
            "/api/v1/application/activateTrainee/{$application->id}",
        )->assertStatus(400);
        $this->assertSame(
            ApplicationStatus::ACCEPTED,
            $application->fresh()->status,
        );
    }

    public function test_queued_acceptance_stays_accepted_after_activation(): void
    {
        $application = Application::factory()->forProgram($this->registrationClosedProgram())->create(['status' => 'accepted']);
        $mail = new ApplicationDecisionMail($application);
        $application->update(['status' => 'active']);
        $restored = unserialize(serialize($mail));
        $this->assertTrue($restored->accepted);
        $this->assertSame(
            'Your Syriatel Training Application Was Accepted',
            $restored->envelope()->subject,
        );
    }

    public function test_activation_is_once_only_and_active_trainees_use_dismissal(): void
    {
        Role::firstOrCreate(['role' => 'TRAINEE']);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->create([
            'department_id' => $department->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $application = Application::factory()->forProgram($this->registrationClosedProgram())->create(['status' => 'accepted']);
        $application
            ->assigns()
            ->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        $this->getJson(
            "/api/v1/application/activateTrainee/{$application->id}",
        )->assertOk();
        $this->getJson(
            "/api/v1/application/activateTrainee/{$application->id}",
        )->assertStatus(400);
        $trainee = $application->trainee()->firstOrFail();
        $this->assertTrue($trainee->user->must_change_password);
        Mail::assertSent(\App\Mail\AccountCreatedMail::class, function ($mail) use ($trainee) {
            parse_str(parse_url($mail->activationUrl, PHP_URL_QUERY), $params);
            return $mail->hasTo($trainee->user->email) && $params['activate'] === '1'
                && \Illuminate\Support\Facades\Password::tokenExists($trainee->user, $params['token']);
        });
        $this->assertSame(1, $application->trainee()->count());
        $this->getJson(
            "/api/v1/application/acceptOrRejectApplicant/{$application->id}/rejected",
        )->assertStatus(400);
        $this->travel(2)->days();
        $this->postJson("/api/v1/trainee/fire/{$trainee->id}", [
            'reason' => 'Documented HR decision',
        ])->assertOk();
        $this->assertSame('fired', $application->fresh()->status->value);
        $this->assertSame('fired', $trainee->fresh()->status->value);
        $this->assertSame('fired', $trainee->user->fresh()->status->value);
        $this->assertSame(
            'Documented HR decision',
            $trainee->fire()->firstOrFail()->reason,
        );
        $this->travel(2)->days();
        $this->postJson("/api/v1/trainee/fire/{$trainee->id}", [
            'reason' => 'Duplicate',
        ])->assertStatus(400);
    }

    private function registrationClosedProgram(): TrainingProgram
    {
        return TrainingProgram::factory()->create([
            'application_start_date' => today()->subDays(7),
            'application_end_date' => today()->subDay(),
            'start_date' => today()->addDay(),
            'end_date' => today()->addDays(30),
            'status' => 'Closed',
        ]);
    }

    public function test_previous_assignment_returns_a_localized_conflict_without_side_effects(): void
    {
        Queue::fake();
        $trainer = Trainer::factory()->forUser(User::factory()->create())
            ->forDepartment(Department::factory()->create())->create();
        $application = Application::factory()->forProgram($this->registrationClosedProgram())->create(['status' => 'pending']);
        $prior = $application->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        $url = "/api/v1/application/{$application->id}/assign/{$trainer->id}";

        foreach (['ar', 'en'] as $locale) {
            $this->getJson($url, ['Accept-Language' => $locale])->assertConflict()->assertExactJson([
                'message' => __('application.duplicate_assignment', [], $locale), 'data' => null,
            ]);
        }
        $this->assertNotSame(__('application.duplicate_assignment', [], 'en'), __('application.duplicate_assignment', [], 'ar'));
        $this->assertSame(ApplicationStatus::PENDING, $application->fresh()->status);
        $this->assertSame($prior->id, $application->assigns()->sole()->id);
        $this->assertDatabaseEmpty('security_audit_events');
        $this->assertDatabaseEmpty('notifications');
        Queue::assertNothingPushed();
    }

    public function test_assignment_notifies_only_the_selected_supervisor_once(): void
    {
        Queue::fake();
        $supervisorRole = Role::firstOrCreate(['role' => 'SUPERVISOR']);
        $trainer = Trainer::factory()->forUser(User::factory()->create())
            ->forDepartment(Department::factory()->create())->create();
        $trainer->user->roles()->attach($supervisorRole);
        $otherSupervisor = User::factory()->create();
        $otherSupervisor->roles()->attach($supervisorRole);

        $application = Application::factory()->forProgram($this->registrationClosedProgram())
            ->create(['status' => ApplicationStatus::PENDING]);
        $assign = "/api/v1/application/{$application->id}/assign/{$trainer->id}";
        $this->getJson($assign)->assertOk();
        $this->getJson($assign)->assertStatus(400);

        $this->actingAs($trainer->user, 'api')->getJson('/api/v1/notification/myNotifications')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'application_assigned')
            ->assertJsonPath('data.0.metadata.application_id', $application->id)
            ->assertJsonPath('data.0.read', false);
        $this->getJson('/api/v1/notification/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);
        $this->actingAs($otherSupervisor, 'api')->getJson('/api/v1/notification/myNotifications')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('notification_deliveries', 1);
        Queue::assertPushed(DeliverInboxPush::class, 1);
    }

    public function test_assignment_and_interview_refresh_status_and_reject_duplicate_scheduling(): void
    {
        Queue::fake();
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->create([
            'department_id' => $department->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $application = Application::factory()->forProgram($this->registrationClosedProgram())->create(['status' => 'pending']);
        $programId = $application->training_program_id;
        $this->getJson("/api/v1/application/{$application->id}/assign/{$trainer->id}")->assertOk();
        $this->assertSame(ApplicationStatus::ASSIGNED, $application->fresh()->status);
        $this->assertSame($programId, $application->fresh()->training_program_id);
        $this->getJson("/api/v1/application/{$application->id}/assign/{$trainer->id}")->assertStatus(400);
        $this->assertSame(1, $application->assigns()->count());
        $application->update(['status' => 'qualified']);
        $body = ['trainer_id' => $trainer->id, 'time' => now()->next('Monday')->setTime(10, 0)->toDateTimeString(), 'duration_minutes' => 30, 'location' => 'HQ'];
        $this->postJson("/api/v1/application/{$application->id}/interview", $body)->assertOk();
        $this->postJson("/api/v1/application/{$application->id}/interview", $body)->assertStatus(400);
        $this->assertSame(1, $application->interviews()->count());
        $this->assertSame(ApplicationStatus::FOR_INTERVIEW, $application->fresh()->status);
    }
}

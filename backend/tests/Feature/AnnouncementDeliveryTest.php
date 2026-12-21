<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\TrainingProgramStatus;
use App\Jobs\DeliverInboxPush;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Department;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class AnnouncementDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/announcement/';

    private const CONTENT = ['title' => 'Schedule update', 'description' => 'Training begins at 9.'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        Bus::fake([DeliverInboxPush::class]);
    }

    public function test_announcements_reach_active_trainees_after_registration_closes(): void
    {
        $program = TrainingProgram::factory()->create([
            'status' => TrainingProgramStatus::CLOSED,
            'application_start_date' => today()->subDays(20),
            'application_end_date' => today()->subDays(10),
            'start_date' => today()->subDay(),
            'end_date' => today()->addDays(10),
        ]);
        $completedProgram = TrainingProgram::factory()->create(['end_date' => today()->subDay()]);
        $supervisor = $this->userWithRole('SUPERVISOR');
        $otherSupervisor = $this->userWithRole('SUPERVISOR');
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->forUser($supervisor)->forDepartment($department)->create();
        $otherTrainer = Trainer::factory()->forUser($otherSupervisor)->forDepartment($department)->create();
        $assigned = $this->enroll($program, $trainer);
        $other = $this->enroll($program, $otherTrainer);
        $former = $this->enroll($completedProgram, $trainer);
        $inactive = $this->enroll($program, $trainer);
        $inactive->trainee()->update(['status' => TraineeStatus::INACTIVE]);

        $this->actingAs($supervisor, 'api')
            ->postJson(self::API.'trainerSendAnnouncement', self::CONTENT)
            ->assertOk()->assertJsonPath('data.audiences_count', 1);
        $this->getJson(self::API.'getSentByMe')->assertOk()
            ->assertJsonPath('data.0.audiences_count', 1);

        $hrAnnouncementId = $this->actingAs($this->userWithRole('HR'), 'api')
            ->postJson(self::API.'hrSendAnnouncement', self::CONTENT)
            ->assertOk()->assertJsonPath('data.audiences_count', 2)->json('data.id');

        $this->actingAs($assigned, 'api')->getJson(self::API.'traineeAnnouncements')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.read', true);
        $this->getJson('/api/v1/notification/myNotifications')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.metadata.announcement_id', $hrAnnouncementId);
        $this->assertDatabaseHas('announcement_audiences', [
            'announcement_id' => $hrAnnouncementId, 'audience_id' => $other->id, 'read' => false,
        ]);

        $this->actingAs($other, 'api')->getJson(self::API.'traineeAnnouncements')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $hrAnnouncementId);
        $this->actingAs($former, 'api')->getJson('/api/v1/notification/myNotifications')
            ->assertUnauthorized()->assertJsonPath('data.reason', 'training_program_ended');
        $this->actingAs($inactive, 'api')->getJson('/api/v1/notification/myNotifications')
            ->assertOk()->assertJsonCount(0, 'data');
        Bus::assertDispatchedTimes(DeliverInboxPush::class, 3);
    }

    public function test_repairing_the_legacy_demo_calendar_restores_scoped_announcement_sending(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 12:00', TrainingProgram::TIMEZONE));
        $description = 'Fictional data for the local HR dashboard.';
        $programs = [];
        foreach ([
            ['Telecom Operations', '2026-09-30', '2026-10-22', '2026-11-07', '2027-01-20'],
            ['Customer Experience', '2026-11-15', '2026-11-29', '2026-12-21', '2027-03-05'],
            ['Data Analytics', '2026-12-01', '2026-12-24', '2027-01-11', '2027-03-27'],
            ['Cloud Infrastructure', '2026-12-27', '2027-01-16', '2027-01-29', '2027-04-13'],
        ] as [$name, $registrationStart, $registrationEnd, $start, $end]) {
            $programs[] = TrainingProgram::factory()->create([
                'name' => "[Demo] $name", 'description' => $description,
                'application_start_date' => $registrationStart, 'application_end_date' => $registrationEnd,
                'start_date' => $start, 'end_date' => $end,
            ]);
        }
        [$telecom, $customer, $analytics, $cloud] = $programs;
        $realProgram = TrainingProgram::factory()->create([
            'name' => '[Demo] Customer Experience',
            'description' => 'Independent program.',
            'application_start_date' => '2027-01-15', 'application_end_date' => '2027-01-26',
            'start_date' => '2027-09-04', 'end_date' => '2027-09-30',
        ]);
        $supervisor = $this->userWithRole('SUPERVISOR');
        $trainer = Trainer::factory()->forUser($supervisor)->forDepartment(Department::factory()->create())->create();
        $telecomTrainee = $this->enroll($telecom, $trainer);
        $customerTrainee = $this->enroll($customer, $trainer);
        $hr = $this->userWithRole('HR');
        $this->actingAs($hr, 'api')->postJson(self::API.'hrSendAnnouncement', self::CONTENT)->assertConflict();
        $this->assertDatabaseCount('announcements', 0);

        $this->artisan('training-programs:repair-demo-calendar', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('2026-12-21', $customer->fresh()->start_date->toDateString());
        $this->artisan('training-programs:repair-demo-calendar')
            ->expectsOutput('Training in progress: [Demo] Telecom Operations')->assertSuccessful();
        $this->assertSame('2027-01-20', $telecom->fresh()->end_date->toDateString());
        $this->assertSame('2027-01-21', $customer->fresh()->start_date->toDateString());
        $this->assertSame('2027-04-06', $analytics->fresh()->start_date->toDateString());
        $this->assertSame('2027-06-21', $cloud->fresh()->start_date->toDateString());
        $this->assertSame('2027-09-04', $realProgram->fresh()->start_date->toDateString());
        $this->assertSame('2026-11-29', $customer->fresh()->application_end_date->toDateString());
        $this->assertDatabaseCount('training_programs', 5);
        $this->assertDatabaseCount('applications', 2);
        $this->artisan('training-programs:repair-demo-calendar')
            ->expectsOutput('No overlapping demo training dates needed repair.')->assertSuccessful();
        $this->assertSame(2, $customer->fresh()->revision);

        $this->actingAs($hr, 'api')->getJson('/api/v1/hr/current/announcements')
            ->assertOk()->assertJsonPath('sending_context.program.id', $telecom->id);
        $id = $this->postJson(self::API.'hrSendAnnouncement', self::CONTENT)
            ->assertOk()->assertJsonPath('data.training_program_id', $telecom->id)
            ->assertJsonPath('data.audiences_count', 1)->json('data.id');
        $this->assertDatabaseHas('announcement_audiences', [
            'announcement_id' => $id, 'audience_id' => $telecomTrainee->id,
        ]);
        $this->assertDatabaseMissing('announcement_audiences', [
            'announcement_id' => $id, 'audience_id' => $customerTrainee->id,
        ]);
        $this->actingAs($supervisor, 'api')->postJson(self::API.'trainerSendAnnouncement', self::CONTENT)
            ->assertOk()->assertJsonPath('data.training_program_id', $telecom->id)->assertJsonPath('data.audiences_count', 1);
    }

    public function test_demo_repair_aborts_without_saving_when_other_programs_still_overlap(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 12:00', TrainingProgram::TIMEZONE));
        $dates = [
            'application_start_date' => '2026-09-30', 'application_end_date' => '2026-10-22',
            'start_date' => '2026-11-07', 'end_date' => '2027-01-20',
        ];
        $first = TrainingProgram::factory()->create(['name' => 'Independent program A'] + $dates);
        $second = TrainingProgram::factory()->create(['name' => 'Independent program B'] + $dates);
        $demo = TrainingProgram::factory()->create([
            'name' => '[Demo] Telecom Operations',
            'description' => 'Fictional data for the local HR dashboard.',
        ] + $dates);

        $message = "Training dates still overlap between Independent program A (#{$first->id}) and Independent program B (#{$second->id}).";
        $this->artisan('training-programs:repair-demo-calendar')->expectsOutput($message)->assertFailed();
        $this->assertSame('2026-11-07', $demo->fresh()->start_date->toDateString());
        $this->assertSame(1, $demo->fresh()->revision);
        $this->artisan('training-programs:repair-demo-calendar', ['--dry-run' => true])
            ->expectsOutput($message)->assertFailed();
    }

    public function test_demo_repair_respects_the_training_planning_horizon(): void
    {
        $this->travelTo(Carbon::parse('2026-12-21 12:00', TrainingProgram::TIMEZONE));
        TrainingProgram::factory()->create([
            'name' => 'Protected program',
            'start_date' => '2027-07-01', 'end_date' => '2028-12-31',
        ]);
        $demo = TrainingProgram::factory()->create([
            'name' => '[Demo] Telecom Operations',
            'description' => 'Fictional data for the local HR dashboard.',
            'start_date' => '2028-12-31', 'end_date' => '2029-01-20',
        ]);

        $this->artisan('training-programs:repair-demo-calendar')
            ->expectsOutput('[Demo] Telecom Operations cannot be moved within the training planning horizon.')
            ->assertFailed();
        $this->assertSame('2028-12-31', $demo->fresh()->start_date->toDateString());
    }

    public function test_both_senders_require_an_unambiguous_in_progress_program(): void
    {
        $this->travelTo(Carbon::parse('2030-07-12 22:00:00', 'UTC'));
        $hr = $this->userWithRole('HR');
        $supervisor = $this->userWithRole('SUPERVISOR');
        $trainer = Trainer::factory()->forUser($supervisor)->forDepartment(Department::factory()->create())->create();
        $dates = [
            'application_start_date' => '2030-06-01', 'application_end_date' => '2030-06-20',
            'start_date' => '2030-07-01', 'end_date' => '2030-07-13',
        ];
        $active = TrainingProgram::factory()->create($dates);
        $overlap = TrainingProgram::factory()->create($dates);
        $registration = TrainingProgram::factory()->create([
            'application_start_date' => '2030-07-12', 'application_end_date' => '2030-07-14',
            'start_date' => '2030-07-20', 'end_date' => '2030-08-20',
        ]);
        $this->enroll($active, $trainer);
        $this->enroll($overlap, $trainer);

        $senders = [
            [$hr, 'hrSendAnnouncement', '/api/v1/hr/current/announcements'],
            [$supervisor, 'trainerSendAnnouncement', self::API.'getSentByMe'],
        ];
        foreach ($senders as [$sender, $action, $list]) {
            $this->actingAs($sender, 'api')->getJson($list)->assertOk()
                ->assertJsonPath('sending_context.program', null)
                ->assertJsonPath('sending_context.blocked_reason', 'multiple_in_progress');
            $this->postJson(self::API.$action, self::CONTENT)->assertConflict();
            $this->postJson(self::API.$action, self::CONTENT, ['X-Training-Program' => (string) $active->id])->assertConflict();
        }
        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
        $existing = Announcement::factory()->for($hr, 'publisher')->for($active)->create(self::CONTENT);
        $this->actingAs($hr, 'api')->putJson(self::API.$existing->id, array_replace(self::CONTENT, ['title' => 'Changed']))
            ->assertConflict();
        $this->assertSame(self::CONTENT['title'], $existing->fresh()->title);
        Bus::assertNothingDispatched();

        $overlap->update(['end_date' => '2030-07-12']);
        foreach ($senders as [$sender, $action, $list]) {
            $this->actingAs($sender, 'api')->getJson($list)->assertOk()
                ->assertJsonPath('sending_context.program.id', $active->id)
                ->assertJsonPath('sending_context.blocked_reason', null);
            $this->postJson(self::API.$action, self::CONTENT, ['X-Training-Program' => (string) $registration->id])
                ->assertConflict()->assertJsonPath('code', 'INVALID_PROGRAM_PHASE');
            $this->postJson(self::API.$action, self::CONTENT, ['X-Training-Program' => (string) $active->id])
                ->assertOk()->assertJsonPath('data.training_program_id', $active->id)
                ->assertJsonPath('data.audiences_count', 1);
        }

        $this->travel(24)->hours();
        foreach ($senders as [$sender, $action, $list]) {
            $this->actingAs($sender, 'api')->getJson($list)->assertOk()
                ->assertJsonPath('sending_context.blocked_reason', 'no_active_program');
            $this->postJson(self::API.$action, self::CONTENT)->assertUnprocessable();
            $this->postJson(self::API.$action, self::CONTENT, ['X-Training-Program' => (string) $active->id])
                ->assertConflict()->assertJsonPath('code', 'PROGRAM_COMPLETED');
        }
        $this->assertDatabaseCount('announcements', 3);
    }

    public function test_empty_audience_returns_an_error_without_creating_an_announcement_or_notification(): void
    {
        $this->actingAs($this->userWithRole('HR'), 'api')
            ->postJson(self::API.'hrSendAnnouncement', self::CONTENT)->assertUnprocessable();
        $this->actingAs($this->userWithRole('SUPERVISOR'), 'api')
            ->postJson(self::API.'trainerSendAnnouncement', self::CONTENT)->assertUnprocessable();

        $this->assertDatabaseCount('announcements', 0);
        $this->assertDatabaseCount('notifications', 0);
        Bus::assertNothingDispatched();
    }

    public function test_hr_edits_the_same_announcement_and_reconciles_audience_and_inbox(): void
    {
        $hr = $this->userWithRole('HR');
        $program = TrainingProgram::factory()->create(['application_end_date' => today()->subDays(3), 'start_date' => today()->subDay(), 'end_date' => today()->addWeek()]);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->forUser($this->userWithRole('SUPERVISOR'))->forDepartment($department)->create();
        $otherTrainer = Trainer::factory()->forUser($this->userWithRole('SUPERVISOR'))
            ->forDepartment(Department::factory()->create())->create();
        $original = $this->enroll($program, $trainer);
        $other = $this->enroll($program, $otherTrainer);

        $created = $this->actingAs($hr, 'api')->postJson(self::API.'hrSendAnnouncement', self::CONTENT + [
            'department_id' => $department->id,
        ])->assertOk()->assertJsonPath('data.audiences_count', 1)->json('data');
        $id = $created['id'];
        $notificationId = Notification::where('event_key', "announcement:$id")->sole()->id;
        $this->actingAs($original, 'api')->getJson(self::API.'traineeAnnouncements')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($other, 'api')->getJson(self::API.'traineeAnnouncements')->assertOk()->assertJsonCount(0, 'data');

        $this->travel(2)->minutes();
        $updated = $this->actingAs($hr, 'api')->putJson(self::API.$id, [
            'title' => 'New schedule', 'description' => 'Training begins at 10.', 'department_id' => null,
        ])->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.created_at', $created['created_at'])
            ->assertJsonPath('data.audiences_count', 2)->json('data');
        $this->assertNotSame($created['updated_at'], $updated['updated_at']);
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('announcement_audiences', 2);
        $this->assertDatabaseHas('notifieds', ['notification_id' => $notificationId, 'notified_id' => $original->id, 'read' => true]);
        $this->assertDatabaseCount('notification_deliveries', 3);
        $this->putJson(self::API.$id, ['title' => 'New schedule', 'description' => 'Training begins at 10.'])
            ->assertOk()->assertJsonPath('data.updated_at', $updated['updated_at']);
        $this->assertDatabaseCount('notification_deliveries', 3);

        $this->actingAs($original, 'api')->getJson('/api/v1/notification/myNotifications')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.title', 'Announcement Updated')
            ->assertJsonPath('data.0.metadata.announcement_id', $id)
            ->assertJsonPath('data.1.id', $notificationId);
        $this->getJson('/api/v1/notification/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);
        $this->getJson(self::API.'traineeAnnouncements')->assertOk()
            ->assertJsonPath('data.0.description', 'Training begins at 10.')
            ->assertJsonPath('data.0.updated_at', $updated['updated_at']);
        $this->getJson('/api/v1/notification/unread-count')->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->actingAs($other, 'api')->getJson('/api/v1/notification/myNotifications')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Announcement Updated');

        $this->travel(1)->minutes();
        $this->actingAs($hr, 'api')->putJson(self::API.$id, self::CONTENT + ['department_id' => $department->id])->assertOk();
        $this->actingAs($other, 'api')->getJson(self::API.'traineeAnnouncements')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/notification/myNotifications')->assertOk()->assertJsonCount(0, 'data');

        $this->travel(1)->minutes();
        $this->actingAs($hr, 'api')->putJson(self::API.$id, [
            'title' => 'Latest schedule', 'description' => 'Training begins at 11.',
        ])->assertOk()->assertJsonPath('data.audiences_count', 1);
        $this->actingAs($original, 'api')->getJson('/api/v1/notification/myNotifications')->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.description', 'An announcement was updated: Latest schedule');
        $this->actingAs($other, 'api')->getJson('/api/v1/notification/myNotifications')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($hr, 'api')->deleteJson(self::API.$id)->assertOk();
        $this->getJson(self::API.'getSentByMe')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('announcement_audiences', 0);
        $this->assertDatabaseMissing('notifications', ['id' => $notificationId]);
        $this->assertDatabaseHas('notifications', ['type' => Notification::ANNOUNCEMENT_SYNC]);
        $this->actingAs($original, 'api')->getJson(self::API.'traineeAnnouncements')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/notification/myNotifications')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson("/api/v1/notification/$notificationId/read")->assertNotFound();
    }

    public function test_announcement_mutations_enforce_ownership_role_and_validation(): void
    {
        $hr = $this->userWithRole('HR');
        $trainer = Trainer::factory()->forUser($this->userWithRole('SUPERVISOR'))
            ->forDepartment(Department::factory()->create())->create();
        $trainee = $this->enroll(TrainingProgram::factory()->create(['application_end_date' => today()->subDays(3), 'start_date' => today()->subDay(), 'end_date' => today()->addDay()]), $trainer);
        $id = $this->actingAs($hr, 'api')->postJson(self::API.'hrSendAnnouncement', self::CONTENT)->assertOk()->json('data.id');

        foreach ([$trainer->user, $trainee] as $unauthorized) {
            $this->actingAs($unauthorized, 'api')->putJson(self::API.$id, self::CONTENT)->assertForbidden();
            $this->deleteJson(self::API.$id)->assertForbidden();
        }
        $this->actingAs($this->userWithRole('HR'), 'api')->putJson(self::API.$id, self::CONTENT)->assertNotFound();
        $this->deleteJson(self::API.$id)->assertNotFound();
        $this->actingAs($hr, 'api')->putJson(self::API.$id, ['title' => '  ', 'description' => ''])->assertUnprocessable();
        $this->putJson(self::API.$id, self::CONTENT + ['department_id' => 9999])->assertUnprocessable();
        $this->putJson(self::API.$id, self::CONTENT + ['department_id' => Department::factory()->create()->id])->assertUnprocessable();
        $this->assertDatabaseHas('announcements', ['id' => $id, 'title' => self::CONTENT['title'], 'department_id' => null]);
        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    private function enroll(TrainingProgram $program, Trainer $trainer): User
    {
        $user = $this->userWithRole('TRAINEE');
        $application = Application::factory()->forProgram($program)->create(['status' => ApplicationStatus::ACTIVE]);
        Trainee::factory()->create([
            'user_id' => $user->id,
            'trainer_id' => $trainer->id,
            'department_id' => $trainer->department_id,
            'application_id' => $application->id,
        ]);

        return $user;
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));

        return $user;
    }
}

<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Department;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\UsesIsolatedForwardMigrations;
use Tests\TestCase;

final class SecurityAuditDecisionsTest extends TestCase
{
    use UsesIsolatedForwardMigrations;

    private User $hr;
    private bool $offline = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => bin2hex(random_bytes(48)), 'app.frontend_url' => 'http://localhost']);
        $this->travelTo(now()->setDateTime(2026, 12, 1, 9, 0));
        $this->hr = User::factory()->create();
        $this->hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        Role::firstOrCreate(['role' => 'SUPERVISOR']);
        Role::firstOrCreate(['role' => 'TRAINEE']);
        $this->actingAs($this->hr, 'api');
        Queue::fake();
        Mail::fake();
        DB::connection()->beforeExecuting(function (string $sql) {
            if ($this->offline && str_starts_with($sql, 'insert into') && str_contains($sql, 'security_audit_events')) {
                throw new RuntimeException('private-diagnostic');
            }
        });
    }

    private function unavailable(callable $request): void
    {
        $count = DB::table('security_audit_events')->count();
        $this->offline = true;
        $request()->assertStatus(503)->assertExactJson(['message' => __('messages.error.server_error', [], 'ar')]);
        $this->offline = false;
        $this->assertDatabaseCount('security_audit_events', $count);
    }

    public function test_supervisor_account_changes_are_atomic_and_survive_deletion(): void
    {
        $this->withHeader('Accept-Language', 'ar');
        $data = ['name' => 'Supervisor', 'email' => 'staff@example.test', 'phone_number' => '0912345678',
            'department_id' => Department::factory()->create()->id];
        $create = fn () => $this->postJson('/api/v1/trainer', $data);
        $this->unavailable($create);
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);
        Queue::assertNothingPushed();
        $create()->assertOk();
        $trainer = Trainer::sole();
        $url = '/api/v1/trainer/'.$trainer->id;
        $department = Department::factory()->create();
        $move = fn () => $this->putJson($url, ['department_id' => $department->id]);
        $this->unavailable($move);
        $this->assertSame($data['department_id'], $trainer->fresh()->department_id);
        $move()->assertOk();
        $move()->assertOk();
        $edit = fn () => $this->putJson($url, ['name' => 'New name']);
        $this->unavailable($edit);
        $this->assertSame($data['name'], $trainer->fresh()->user->name);
        $edit()->assertOk();
        $delete = fn () => $this->deleteJson($url);
        $this->unavailable($delete);
        $this->assertTrue($trainer->fresh()->user->roles()->exists());
        $delete()->assertOk();
        $this->assertDatabaseHas('users', ['id' => $trainer->user_id, 'status' => 'inactive', 'password' => null]);
        $this->assertDatabaseHas('trainers', ['id' => $trainer->id, 'current_profile' => null]);
        $this->assertFalse($trainer->fresh()->user->roles()->exists());
        $this->assertDatabaseCount('supervisor_identity_history', 3);
        $events = DB::table('security_audit_events')->where('resource_id', $trainer->user_id)->get();
        $this->assertEqualsCanonicalizing(['supervisor_created', 'supervisor_transferred', 'supervisor_updated', 'supervisor_deleted'],
            $events->pluck('action')->all());
        $this->assertSame($data['department_id'], json_decode($events->firstWhere('action', 'supervisor_transferred')->metadata, true)['previous_department_id']);
        $this->assertStringNotContainsString($data['email'], $events->toJson());
    }

    public function test_decisions_and_interviews_commit_once_and_roll_back_on_storage_failure(): void
    {
        $this->withHeader('Accept-Language', 'ar');
        $program = TrainingProgram::factory()->create([
            'application_start_date' => today()->subDays(30), 'application_end_date' => today()->subDay(),
            'start_date' => today()->addDays(10), 'end_date' => today()->addMonths(3), 'status' => 'Closed',
        ]);
        $application = Application::factory()->forProgram($program)->create(['status' => 'pending']);
        $trainer = Trainer::factory()->forUser(User::factory()->create())->forDepartment(Department::factory()->create())->create();
        $trainer->user->roles()->attach(Role::where('role', 'SUPERVISOR')->firstOrFail());
        $base = '/api/v1/application';
        $id = $application->id;
        $assign = fn () => $this->getJson("$base/$id/assign/$trainer->id");
        $this->unavailable($assign);
        $this->assertFalse($application->assigns()->exists());
        $this->assertDatabaseCount('notifications', 0);
        $assign()->assertOk();
        $this->actingAs($trainer->user, 'api');
        $screen = fn () => $this->getJson("$base/trainer/$id/accepted");
        $this->unavailable($screen);
        $this->assertSame('assigned', $application->fresh()->status->value);
        $screen()->assertOk();
        $this->actingAs($this->hr, 'api');
        $body = ['trainer_id' => $trainer->id, 'time' => '2026-12-02 10:00', 'duration_minutes' => 60, 'location' => 'HQ'];
        $schedule = fn () => $this->postJson("$base/$id/interview", $body);
        $this->unavailable($schedule);
        $this->assertFalse($application->interviews()->exists());
        $schedule()->assertOk();
        $interview = $application->interviews()->sole();
        $url = "$base/$id/interview/$interview->id";
        $this->patchJson($url, $body + ['schedule_version' => 0])->assertOk();
        $move = fn () => $this->patchJson($url, ['location' => 'Room 3', 'schedule_version' => 0] + $body);
        $this->unavailable($move);
        $this->assertSame('HQ', $interview->fresh()->location);
        $move()->assertOk();
        $cancel = fn () => $this->patchJson("$url/cancel", ['schedule_version' => 1]);
        $this->unavailable($cancel);
        $this->assertNull($interview->fresh()->cancelled_at);
        $cancel()->assertOk();
        $schedule()->assertOk();
        $interview = $application->interviews()->latest('id')->first();
        $this->travelTo($interview->time);
        $this->actingAs($trainer->user, 'api');
        $result = fn () => $this->patchJson("$base/trainer/$interview->id/interview/result", [
            'evaluation' => 90, 'feedback' => ['interviewer_position' => 'Supervisor', 'strengths' => 'Good communication',
                'weaknesses' => 'Needs practice', 'recommendation' => 'accepted', 'reason' => 'Relevant experience',
                'hosting_entities' => ['Network Operations']],
        ]);
        $this->unavailable($result);
        $this->assertNull($interview->fresh()->evaluation);
        $result()->assertOk();
        $this->actingAs($this->hr, 'api');
        $accept = fn () => $this->getJson("$base/acceptOrRejectApplicant/$id/accepted");
        $this->unavailable($accept);
        Mail::assertNothingQueued();
        $accept()->assertOk();
        $activate = fn () => $this->getJson("$base/activateTrainee/$id");
        $this->unavailable($activate);
        $this->assertDatabaseMissing('users', ['email' => $application->email]);
        $this->assertFalse($application->trainee()->exists());
        $activate()->assertOk();
        $other = Application::factory()->forProgram($program)->create(['status' => 'assigned']);
        $other->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        $this->actingAs($trainer->user, 'api');
        $reject = fn () => $this->getJson("$base/trainer/$other->id/rejected");
        $this->unavailable($reject);
        $reject()->assertOk();
        $this->assertSame('pending', $other->fresh()->status->value);
        $this->actingAs($this->hr, 'api');
        $this->getJson("$base/$other->id/assign/$trainer->id")->assertConflict();
        $this->assertSame('pending', $other->fresh()->status->value);
        $decline = fn () => $this->getJson("$base/acceptOrRejectApplicant/$other->id/rejected");
        $this->unavailable($decline);
        $decline()->assertOk();

        $events = DB::table('security_audit_events')->where('program_id', $program->id)->get();
        $this->assertEqualsCanonicalizing(['application_assigned', 'screening_accepted', 'interview_scheduled',
            'interview_rescheduled', 'interview_cancelled', 'interview_scheduled', 'interview_result',
            'admission_accepted', 'enrollment_activated', 'screening_rejected', 'admission_rejected'], $events->pluck('action')->all());
        foreach ($events as $event) {
            $supervisor = in_array($event->action, ['screening_accepted', 'screening_rejected', 'interview_result'], true);
            $this->assertSame($supervisor ? $trainer->user_id : $this->hr->id, $event->actor_id);
            $this->assertSame($supervisor ? 'SUPERVISOR' : 'HR', $event->actor_role);
            $this->assertNotNull($event->request_id);
        }
        $this->assertStringNotContainsString('Relevant experience', $events->toJson());
    }
}

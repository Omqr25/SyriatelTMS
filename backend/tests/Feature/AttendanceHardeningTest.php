<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\TrainingProgramStatus;
use App\Enums\UserRole;
use App\Jobs\DeliverInboxPush;
use App\Models\Absence;
use App\Models\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AttendanceFixtures;
use Tests\Support\IsolatedTestDatabase;
use Tests\Support\FailsAuditInsert;
use Tests\TestCase;

class AttendanceHardeningTest extends TestCase
{
    use FailsAuditInsert;
    use AttendanceFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'Asia/Damascus'));
        Queue::fake();
    }

    public function test_unassigned_leave_does_not_grant_access_to_a_supervisor_without_a_profile(): void
    {
        $leave = $this->attendanceLeave($this->attendanceTrainee(), ['trainer_id' => null]);

        $this->actingAs($this->attendanceUser(UserRole::TRAINER), 'api')
            ->getJson("/api/v1/vacation_request/find/{$leave->id}")->assertForbidden();
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api')
            ->getJson("/api/v1/vacation_request/find/{$leave->id}")->assertNotFound();
        $leave->update(['status' => 'accepted']);
        $this->getJson("/api/v1/vacation_request/find/{$leave->id}")->assertOk();
    }

    public function test_absence_picker_uses_the_assigned_trainees_actual_training_period(): void
    {
        $eligible = $this->attendanceTrainee();
        $registrationOpen = $this->attendanceTrainee();
        $unassigned = $this->attendanceTrainee();
        $unassigned->application->trainingProgram->forceFill(['status' => TrainingProgramStatus::CLOSED])->save();
        $eligible->application->trainingProgram->forceFill([
            'status' => TrainingProgramStatus::CLOSED,
            'start_date' => today(),
            'end_date' => today(),
        ])->save();
        $registrationOpen->update(['trainer_id' => $eligible->trainer_id]);
        $registrationOpen->application->trainingProgram->update([
            'start_date' => today()->addDay(),
        ]);
        $url = '/api/v1/absence/eligible-trainees';

        $this->actingAs($eligible->user, 'api')->getJson($url)->assertForbidden();
        $this->actingAs($eligible->trainer->user, 'api')->getJson($url)
            ->assertOk()->assertJsonPath('data', [['id' => $eligible->id, 'name' => $eligible->user->name]]);
        $this->getJson('/api/v1/trainee/trainer')->assertOk()
            ->assertJsonPath('data.0.id', $registrationOpen->id);
        $this->postJson("/api/v1/absence/recordAbsence/{$eligible->id}", ['reason' => 'Absent today'])->assertOk();

        $eligible->application->update(['status' => ApplicationStatus::COMPLETED]);
        $this->getJson($url)->assertOk()->assertJsonPath('data', []);
    }

    public function test_approval_rechecks_both_program_bounds_and_allows_past_leave(): void
    {
        $trainee = $this->attendanceTrainee();
        $program = $trainee->application->trainingProgram;
        $past = $this->attendanceLeave($trainee, ['start_date' => '2026-11-24', 'end_date' => '2026-11-24']);
        $pending = $this->attendanceLeave($trainee);
        $this->actingAs($trainee->trainer->user, 'api');

        $program->update(['start_date' => '2026-11-25', 'end_date' => '2026-11-28']);
        $this->patchJson("/api/v1/vacation_request/decide/{$past->id}", ['status' => 'accepted'])
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->patchJson("/api/v1/vacation_request/decide/{$pending->id}", ['status' => 'accepted'])
            ->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->assertSame('pending', $pending->fresh()->status->value);
        $this->assertDatabaseMissing('notifications', ['event_key' => "vacation_request_decided:{$pending->id}:accepted"]);
        $this->patchJson("/api/v1/vacation_request/decide/{$pending->id}", ['status' => 'rejected'])->assertOk();

        $program->update(['start_date' => '2026-11-24']);
        $this->patchJson("/api/v1/vacation_request/decide/{$past->id}", ['status' => 'accepted'])
            ->assertOk()->assertJsonPath('data.status', 'accepted');
    }

    public function test_only_the_assigned_supervisor_can_record_once_per_day_even_after_reassignment(): void
    {
        $trainee = $this->attendanceTrainee();
        $other = $this->attendanceTrainee()->trainer;
        $url = "/api/v1/absence/recordAbsence/{$trainee->id}";

        $this->actingAs($other->user, 'api')->postJson($url, ['reason' => 'Absent today'])->assertForbidden();
        $this->actingAs($trainee->trainer->user, 'api')->postJson($url, ['reason' => 'Absent today'])->assertOk();
        $this->postJson($url, ['reason' => 'Absent today'])->assertStatus(400);

        $trainee->update(['trainer_id' => $other->id]);
        $this->actingAs($other->user, 'api')->postJson($url, ['reason' => 'Absent today'])->assertStatus(400);
        $this->assertDatabaseCount('absences', 1);
    }

    public function test_absence_respects_damascus_dates_program_boundaries_and_working_days(): void
    {
        $trainee = $this->attendanceTrainee();
        $this->actingAs($trainee->trainer->user, 'api');
        $url = "/api/v1/absence/recordAbsence/{$trainee->id}";

        foreach (['2026-11-21' => 409, '2026-11-27' => 422, '2026-11-28' => 422, '2026-12-16' => 409] as $date => $code) {
            $this->travelTo(Carbon::parse("$date 09:00", 'Asia/Damascus'));
            $this->postJson($url, ['reason' => 'Absent today'], ['Accept-Language' => 'ar'])->assertStatus($code);
        }
        $this->assertDatabaseEmpty('absences');
        $this->travelTo(Carbon::parse('2026-11-27 09:00', 'Asia/Damascus'));
        $this->postJson($url, ['reason' => 'Absent today'], ['Accept-Language' => 'ar'])->assertUnprocessable()
            ->assertJsonPath('message', 'يمكن تسجيل الغياب في أيام العمل خلال فترة التدريب فقط. الجمعة والسبت عطلة.');

        $this->travelTo(Carbon::parse('2026-11-21 21:30:00', 'UTC'));
        $this->postJson($url, ['reason' => 'Absent today'])->assertOk()->assertJsonPath('data.date', '22-11-2026');
        $this->travelTo(Carbon::parse('2026-12-15 10:00', 'Asia/Damascus'));
        $this->postJson($url, ['reason' => 'Absent today'])->assertOk()->assertJsonPath('data.date', '15-12-2026');
    }

    public function test_inactive_and_ended_enrollments_reject_attendance_and_leave_writes(): void
    {
        $trainee = $this->attendanceTrainee();
        $leave = $this->attendanceLeave($trainee);

        foreach ([
            [TraineeStatus::COMPLETED, ApplicationStatus::COMPLETED, '2026-12-15', 401],
            [TraineeStatus::FIRED, ApplicationStatus::FIRED, '2026-12-15', 403],
            [TraineeStatus::ACTIVE, ApplicationStatus::ACTIVE, '2026-11-24', 401],
        ] as [$traineeStatus, $applicationStatus, $programEnd, $traineeDeniedStatus]) {
            $trainee->update(['status' => $traineeStatus]);
            $trainee->application->update(['status' => $applicationStatus]);
            $trainee->application->trainingProgram->update(['end_date' => $programEnd]);

            $this->actingAs($trainee->trainer->user, 'api')
                ->postJson("/api/v1/absence/recordAbsence/{$trainee->id}", ['reason' => 'Absent today'])->assertStatus($applicationStatus === ApplicationStatus::ACTIVE ? 409 : 403);
            $this->patchJson("/api/v1/vacation_request/decide/{$leave->id}", ['status' => 'accepted'])->assertForbidden();
            $listing = $this->actingAs($trainee->user, 'api')->getJson('/api/v1/vacation_request/listForTrainee');
            if ($traineeDeniedStatus === 401) {
                $listing->assertUnauthorized();
            } else {
                $listing->assertOk()->assertJsonPath('data.0.can_edit', false)->assertJsonPath('extraData.can_request', false);
            }
            $this->putJson("/api/v1/vacation_request/update/{$leave->id}", ['reason' => 'Change'])->assertStatus($traineeDeniedStatus);
            $this->deleteJson("/api/v1/vacation_request/{$leave->id}")->assertStatus($traineeDeniedStatus);
            $this->postJson('/api/v1/vacation_request', [
                'start_date' => '2026-11-27', 'end_date' => '2026-11-30', 'reason' => 'Travel',
            ])->assertStatus($traineeDeniedStatus);
        }
        $this->assertDatabaseEmpty('notifications');
    }

    public function test_leave_creation_and_partial_updates_validate_the_resulting_range_and_allow_single_day(): void
    {
        $trainee = $this->attendanceTrainee();
        $this->actingAs($trainee->user, 'api');
        $data = ['start_date' => '2026-11-26', 'end_date' => '2026-11-26', 'reason' => 'Appointment'];
        $url = '/api/v1/vacation_request';

        $this->postJson($url, ['start_date' => '2026-11-24'] + $data)->assertJsonValidationErrors('start_date');
        $this->postJson($url, ['end_date' => '2026-12-16'] + $data)->assertJsonValidationErrors('end_date');
        $this->postJson($url, ['end_date' => '2026-11-25'] + $data)->assertJsonValidationErrors('end_date');
        $this->postJson($url, ['start_date' => '2026-11-26T00:00:00+00:00'] + $data)->assertJsonValidationErrors('start_date');
        $leaveId = $this->postJson($url, $data)->assertOk()
            ->assertJsonPath('data.start_date', '2026-11-26')
            ->assertJsonPath('data.submitted_at', '2026-11-25T10:00:00+03:00')
            ->assertJsonPath('data.can_edit', true)->json('data.id');

        $createdNotice = Notification::where('event_key', "vacation_request_created:{$leaveId}")->firstOrFail();
        $this->assertSame($trainee->trainer->user_id, $createdNotice->notified()->sole()->notified_id);

        $update = "{$url}/update/{$leaveId}";
        $this->putJson($update, ['start_date' => '2026-11-27'])->assertJsonValidationErrors('end_date');
        $this->putJson($update, ['end_date' => '2026-11-25'])->assertJsonValidationErrors('end_date');
        $this->putJson($update, ['end_date' => '2026-12-16'])->assertJsonValidationErrors('end_date');
        $this->putJson($update, ['end_date' => '2026-11-27'])->assertOk();
        $this->putJson($update, ['start_date' => '2026-11-27'])->assertOk()
            ->assertJsonPath('data.start_date', '2026-11-27')->assertJsonPath('data.end_date', '2026-11-27');
        $this->putJson($update, ['reason' => 'New reason'])->assertOk()->assertJsonPath('data.reason', 'New reason');

        $trainee->application->trainingProgram->update(['end_date' => '2026-11-26']);
        $this->putJson($update, ['reason' => 'Date moved'])->assertJsonValidationErrors('end_date');
        $this->deleteJson("{$url}/{$leaveId}")->assertOk();
        $this->assertDatabaseHas('vacation_requests', ['id' => $leaveId, 'status' => 'cancelled']);
    }

    public function test_pending_leave_remains_editable_and_cancellable_on_the_start_date_in_damascus(): void
    {
        $trainee = $this->attendanceTrainee();
        $leave = $this->attendanceLeave($trainee, ['start_date' => '2026-11-26 12:30:00']);
        $this->actingAs($trainee->user, 'api');
        $this->travelTo(Carbon::parse('2026-11-25 20:59:00', 'UTC'));
        $this->getJson('/api/v1/vacation_request/listForTrainee')->assertOk()
            ->assertJsonPath('extraData.earliest_leave_date', '2026-11-25')->assertJsonPath('data.0.can_cancel', true);

        $this->travelTo(Carbon::parse('2026-11-25 21:00:00', 'UTC'));
        $this->getJson('/api/v1/vacation_request/listForTrainee')->assertOk()
            ->assertJsonPath('extraData.earliest_leave_date', '2026-11-26')
            ->assertJsonPath('data.0.can_cancel', true)->assertJsonPath('data.0.can_edit', true);
        $this->putJson("/api/v1/vacation_request/update/{$leave->id}", ['reason' => 'Change'])
            ->assertOk()->assertJsonPath('data.reason', 'Change');
        $this->deleteJson("/api/v1/vacation_request/{$leave->id}")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_only_terminal_decisions_generate_one_matching_inbox_event_and_outbox_entry(): void
    {
        $trainee = $this->attendanceTrainee();
        $this->actingAs($trainee->trainer->user, 'api');
        foreach (['accepted' => 'Approved', 'rejected' => 'Rejected'] as $status => $label) {
            $leave = $this->attendanceLeave($trainee, ['start_date' => '2026-11-24']);
            $url = "/api/v1/vacation_request/decide/{$leave->id}";
            foreach (['pending', 'cancelled', 'invalid'] as $invalid) {
                $this->patchJson($url, ['status' => $invalid])->assertJsonValidationErrors('status');
            }
            $event = "vacation_request_decided:{$leave->id}:{$status}";
            $this->assertDatabaseMissing('notifications', ['event_key' => $event]);

            $this->assertAuditRollback(fn () => $this->patchJson($url, ['status' => $status]));
            $this->assertSame('pending', $leave->fresh()->status->value);
            $this->assertDatabaseMissing('notifications', ['event_key' => $event]);
            $this->patchJson($url, ['status' => $status])->assertOk()
                ->assertJsonPath('data.status', $status)->assertJsonPath('data.can_decide', false);
            $this->patchJson($url, ['status' => $status === 'accepted' ? 'rejected' : 'accepted'])->assertForbidden();

            $audit = DB::table('security_audit_events')->where('resource_type', 'leave_request')
                ->where('resource_id', $leave->id)->where('outcome', 'success')->sole();
            $this->assertSame('leave_'.strtolower($label), $audit->action);
            $this->assertSame($trainee->trainer->user_id, $audit->actor_id);
            $notification = Notification::where('event_key', $event)->sole();
            $this->assertSame("Vacation Request {$label}", $notification->title);
            $this->assertSame($status, $notification->metadata['status']);
            $recipient = $notification->notified()->sole();
            $this->assertSame($trainee->user_id, $recipient->notified_id);
            $this->assertDatabaseHas('notification_deliveries', ['notified_id' => $recipient->id]);
        }
        $this->assertDatabaseCount('notification_deliveries', 2);
        Queue::assertPushed(DeliverInboxPush::class, 2);
    }

    public function test_legacy_non_terminal_event_does_not_suppress_the_valid_decision(): void
    {
        $trainee = $this->attendanceTrainee();
        $leave = $this->attendanceLeave($trainee);
        $legacy = Notification::create([
            'event_key' => "vacation_request_decided:{$leave->id}",
            'type' => 'vacation_request_decided',
            'title' => 'Vacation Request Rejected',
            'description' => 'Legacy incorrect decision',
            'notifier_id' => $trainee->trainer->user_id,
            'metadata' => ['vacation_request_id' => $leave->id, 'status' => 'pending'],
        ]);
        $legacy->notified()->create(['notified_id' => $trainee->user_id]);

        $this->actingAs($trainee->trainer->user, 'api')
            ->patchJson("/api/v1/vacation_request/decide/{$leave->id}", ['status' => 'accepted'])->assertOk();

        $decision = Notification::where('event_key', "vacation_request_decided:{$leave->id}:accepted")->sole();
        $this->assertSame('accepted', $decision->metadata['status']);
        $this->assertSame('pending', $legacy->fresh()->metadata['status']);
        $recipient = $decision->notified()->sole();
        $this->assertSame($trainee->user_id, $recipient->notified_id);
        $this->assertDatabaseHas('notification_deliveries', ['notified_id' => $recipient->id]);
    }

    public function test_existing_accepted_leave_excuses_new_absences_regardless_of_time_of_day(): void
    {
        $trainee = $this->attendanceTrainee();
        $leave = $this->attendanceLeave($trainee, ['status' => 'accepted', 'start_date' => '2026-11-25 12:00:00']);
        $this->actingAs($trainee->trainer->user, 'api')->postJson("/api/v1/absence/recordAbsence/{$trainee->id}", ['reason' => 'Absent today'])
            ->assertOk()->assertJsonPath('data.status', 'absent')->assertJsonPath('data.classification', 'excused');
    }

    public function test_role_scoped_lists_are_paginated_stably_without_per_row_queries(): void
    {
        $trainee = $this->attendanceTrainee();
        $other = $this->attendanceTrainee();
        $other->update(['trainer_id' => $trainee->trainer_id]);

        $absenceIds = [];
        $leaveIds = [];
        for ($day = 0; $day < 28; $day++) {
            $subject = $day % 2 ? $trainee : $other;
            $leaveIds[] = $this->attendanceLeave($subject, ['created_at' => now()])->id;
            $absenceIds[] = Absence::factory()->create([
                'trainee_id' => $subject->id, 'trainer_id' => $subject->trainer_id, 'date' => today()->subDays($day),
            ])->id;
        }

        $supervisor = $trainee->trainer->user;
        $this->actingAs($supervisor, 'api');
        foreach ([
            ['/api/v1/absence/findAll', $absenceIds[0], 25],
            ['/api/v1/attendance/absences', $absenceIds[0], 10],
            ['/api/v1/vacation_request/listForTrainer', end($leaveIds), 10],
        ] as [$url, $firstId, $perPage]) {
            DB::enableQueryLog();
            $first = $this->getJson($url)->assertOk()->assertJsonCount($perPage, 'data')
                ->assertJsonPath('meta.total', 28)->assertJsonPath('meta.last_page', (int) ceil(28 / $perPage))
                ->assertJsonPath('data.0.id', $firstId);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            DB::flushQueryLog();
            $this->assertLessThan(15, $queries);
            $second = $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(min($perPage, 28 - $perPage), 'data')->assertJsonPath('meta.current_page', 2);
            $this->assertEmpty(array_intersect(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')));
        }

        $this->actingAs($trainee->user, 'api')->getJson('/api/v1/absence/findAll')->assertJsonPath('meta.total', 14);
        $this->getJson('/api/v1/vacation_request/listForTrainee')->assertJsonPath('meta.total', 14);
        $this->actingAs($this->attendanceUser(UserRole::TRAINING_TEAM), 'api')->getJson('/api/v1/absence/findAll')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.date', '25-11-2026');
        $this->getJson('/api/v1/absence/findAll?name=NoSuchName')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/absence/findAll?date=2026-11-24')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_retained_profiles_do_not_grant_absence_history_after_role_revocation(): void
    {
        $trainee = $this->attendanceTrainee();
        $absence = Absence::factory()->create([
            'trainee_id' => $trainee->id,
            'trainer_id' => $trainee->trainer_id,
            'date' => today(),
            'reason' => 'Private absence reason',
        ]);

        foreach ([$trainee->trainer->user, $trainee->user] as $user) {
            $this->actingAs($user, 'api');
            $this->getJson('/api/v1/absence/findAll')->assertOk()
                ->assertJsonPath('data.0.id', $absence->id)
                ->assertJsonPath('data.0.reason', 'Private absence reason');

            $user->roles()->detach();

            $this->getJson('/api/v1/absence/findAll')->assertOk()
                ->assertJsonPath('data', [])
                ->assertJsonPath('meta.total', 0)
                ->assertJsonMissing(['reason' => 'Private absence reason']);
        }
    }

    public function test_daily_unique_migration_preserves_legacy_records_without_permitting_new_duplicates(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The migration replay uses transactional SQLite DDL.');
        }
        $trainee = $this->attendanceTrainee();
        $migration = require database_path('migrations/2026_11_25_000001_enforce_unique_daily_absences.php');
        IsolatedTestDatabase::verify($this->app);
        $migration->down();
        $attributes = [
            'date' => '2026-11-25', 'trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id,
        ];

        $first = Absence::factory()->create($attributes + ['reason' => 'First entry']);
        Absence::factory()->create($attributes + ['reason' => 'Historical duplicate']);
        Absence::factory()->create($attributes + ['reason' => 'Second historical duplicate']);
        $migration->up();

        $this->assertDatabaseCount('absences', 3);
        $attributes['date'] = $first->getRawOriginal('date');
        $this->assertDatabaseHas('absences', $attributes + ['reason' => 'First entry', 'is_canonical' => true]);
        $this->assertDatabaseHas('absences', $attributes + ['reason' => 'Historical duplicate', 'is_canonical' => null]);
        $this->assertDatabaseHas('absences', $attributes + ['reason' => 'Second historical duplicate', 'is_canonical' => null]);
        $this->expectException(UniqueConstraintViolationException::class);
        Absence::factory()->create($attributes);
    }

    public function test_privileged_attendance_and_leave_detail_audits_and_scoped_misses(): void
    {
        $trainee = $this->attendanceTrainee();
        $other = $this->attendanceTrainee();
        $leave = $this->attendanceLeave($trainee, ['status' => 'accepted']);
        $outside = $this->attendanceLeave($other);
        $supervisor = $trainee->trainer->user;
        $hr = $this->attendanceUser(UserRole::TRAINING_TEAM);
        $this->actingAs($supervisor, 'api')->getJson('/api/v1/vacation_request/find/'.$outside->id)->assertForbidden();
        foreach ([
            [$supervisor, 'attendance_record', '/api/v1/attendance/trainees/', $trainee->id, $other->id],
            [$hr, 'leave_request', '/api/v1/vacation_request/find/', $leave->id, $outside->id],
        ] as [$actor, $type, $path, $visible, $foreign]) {
            $this->actingAs($actor, 'api');
            $this->assertAuditRollback(fn () => $this->getJson($path.$visible));
            $this->getJson($path.$visible)->assertOk();
            $this->assertDatabaseHas('security_audit_events', [
                'action' => 'view', 'resource_type' => $type, 'resource_id' => $visible, 'actor_id' => $actor->id,
            ]);
            $body = $this->getJson($path.$foreign)->assertNotFound()->json();
            $this->getJson($path.'999999')->assertNotFound();
            $misses = DB::table('security_audit_events')->where('resource_type', $type)
                ->where('action', 'scoped_lookup')->get();
            $this->assertCount(2, $misses);
            foreach ($misses as $event) {
                $this->assertSame('failure', $event->outcome);
                $this->assertNull($event->resource_id);
                $this->assertSame($actor->id, $event->actor_id);
                $this->assertNotNull($event->request_id);
                $this->assertSame(['http_status' => 404], json_decode($event->metadata, true));
            }
            $armed = true;
            DB::connection()->beforeExecuting(function (string $sql) use (&$armed) {
                if ($armed && str_starts_with($sql, 'insert into') && str_contains($sql, 'security_audit_events')) {
                    $armed = false;
                    throw new \RuntimeException('private audit diagnostic');
                }
            });
            $this->getJson($path.$foreign)->assertNotFound()->assertExactJson($body);
            $this->assertFalse($armed);
        }
        $this->actingAs($trainee->user, 'api')->getJson('/api/v1/vacation_request/find/'.$leave->id)->assertOk();
        $this->assertSame(2, DB::table('security_audit_events')->where('action', 'view')->count());
    }

    public function test_absence_history_is_atomic_and_unchanged_edits_are_skipped(): void
    {
        $trainee = $this->attendanceTrainee();
        $this->actingAs($trainee->trainer->user, 'api');
        $create = fn () => $this->postJson("/api/v1/absence/recordAbsence/{$trainee->id}", ['reason' => 'Private reason']);
        $this->assertAuditRollback($create);
        $this->assertDatabaseEmpty('absences');
        $create()->assertOk();
        $absence = Absence::sole();
        $url = '/api/v1/absence/'.$absence->id;
        $edit = fn () => $this->patchJson($url, ['reason' => 'Updated reason']);
        $this->assertAuditRollback($edit);
        $this->assertSame('Private reason', $absence->fresh()->reason);
        $edit()->assertOk();
        $edit()->assertOk();
        $delete = fn () => $this->deleteJson($url);
        $this->assertAuditRollback($delete);
        $this->assertFalse($absence->fresh()->trashed());
        $delete()->assertOk();
        $this->assertSoftDeleted($absence);
        $events = DB::table('security_audit_events')->where('resource_type', 'absence')->where('resource_id', $absence->id)->get();
        $this->assertEqualsCanonicalizing(['absence_created', 'absence_updated', 'absence_deleted'], $events->pluck('action')->all());
        $this->assertStringNotContainsString('reason', $events->toJson());
    }
}

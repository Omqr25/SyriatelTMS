<?php

namespace Tests\Feature;

use App\Jobs\SendInterviewEmailJob;
use App\Models\Application;
use App\Models\Department;
use App\Models\Interview;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Jobs\DeliverInboxPush;
use App\Models\Notification;
use Carbon\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Support\UsesIsolatedForwardMigrations;
use Tests\Support\FailsAuditInsert;
use Tests\TestCase;

class InterviewSchedulingTest extends TestCase
{
    use FailsAuditInsert;
    // Business assertions need isolation without rolling back the retained certificate archive.
    use UsesIsolatedForwardMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Asia/Damascus'));
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        Queue::fake();
    }

    private function trainer(): Trainer
    {
        return Trainer::factory()->create([
            'department_id' => Department::factory()->create()->id,
            'user_id' => User::factory()->create()->id,
        ]);
    }

    private function recruitmentProgram(): TrainingProgram
    {
        return TrainingProgram::factory()->create([
            'application_start_date' => today()->subDays(30),
            'application_end_date' => today()->subDay(),
            'start_date' => today()->addDays(10),
            'end_date' => today()->addMonths(3),
            'status' => 'Closed',
        ]);
    }

    private function application(Trainer $trainer, ?TrainingProgram $program = null): Application
    {
        $application = Application::factory()->forProgram($program ?? $this->recruitmentProgram())->create(['status' => 'qualified']);
        $application->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);

        return $application;
    }

    private function feedback(): array
    {
        return [
            'interviewer_position' => 'Network Engineering Supervisor',
            'strengths' => 'Explained network fundamentals clearly.',
            'weaknesses' => 'Needs more practice with troubleshooting.',
            'recommendation' => 'accepted',
            'reason' => 'Relevant technical foundation for the training program.',
            'hosting_entities' => ['Network Operations', 'Service Assurance'],
        ];
    }

    public function test_scheduling_links_the_appointment_changes_status_and_triggers_notifications(): void
    {
        $trainer = $this->trainer();
        $application = $this->application($trainer);
        $time = now()->addDay()->setTime(10, 0)->toDateTimeString();
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $time, 'duration_minutes' => 60, 'location' => 'HQ meeting room',
        ])->assertOk();
        $interview = $application->interviews()->firstOrFail();
        $this->assertSame($trainer->id, $interview->trainer_id);
        $this->assertSame($time, $interview->time->toDateTimeString());
        $this->assertSame(60, $interview->duration_minutes);
        $this->assertSame(Carbon::parse($time)->addHour()->toDateTimeString(), $interview->end_time->toDateTimeString());
        $this->assertSame('HQ meeting room', $interview->location);
        $this->assertSame('for interview', $application->fresh()->status->value);
        Queue::assertPushed(SendInterviewEmailJob::class, 2);
        foreach (['applicant', 'supervisor'] as $recipient) {
            Queue::assertPushed(SendInterviewEmailJob::class, fn ($job) => $job->recipient === $recipient && $job->application->id === $application->id && $job->interview->id === $interview->id);
        }
        $notification = Notification::where('event_key', 'interview:'.$interview->id)->firstOrFail();
        $this->assertSame($application->id, $notification->metadata['application_id']);
        $recipient = $notification->notified()->where('notified_id', $trainer->user_id)->firstOrFail();
        $this->assertDatabaseHas('notification_deliveries', ['notified_id' => $recipient->id]);
        Queue::assertPushed(DeliverInboxPush::class);
    }

    public function test_hr_reschedules_only_the_pending_interview_and_reissues_its_notifications(): void
    {
        $hr = auth('api')->user();
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $application = $this->application($trainer);
        $original = ['trainer_id' => $trainer->id, 'time' => '2026-12-02 10:00', 'duration_minutes' => 60, 'location' => 'HQ'];
        $this->postJson("/api/v1/application/{$application->id}/interview", $original)->assertOk();
        $interview = $application->interviews()->sole();
        $url = "/api/v1/application/{$application->id}/interview/{$interview->id}";
        $other = $this->application($trainer, $application->trainingProgram);
        $this->postJson("/api/v1/application/{$other->id}/interview", array_replace($original, ['time' => '2026-12-02 12:00']))->assertOk();
        Queue::fake();

        $payload = $original + ['schedule_version' => 0];
        $this->patchJson($url, array_replace($payload, ['time' => '2026-12-02 11:30']))->assertBadRequest();
        $this->patchJson($url, array_replace($payload, ['time' => '2026-12-03 15:01']))->assertUnprocessable();
        foreach (['2026-12-04 10:00', '2026-12-05 10:00', '2026-12-06T00:30:00+14:00'] as $time) {
            $this->patchJson($url, array_replace($payload, ['time' => $time]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.time.0', __('interview.non_working_day'));
        }
        $this->assertSame('2026-12-02 10:00:00', $interview->fresh()->time->toDateTimeString());
        $this->patchJson($url, $payload)->assertOk();
        Queue::assertNothingPushed();

        $new = array_replace($payload, ['time' => '2026-12-02 10:30', 'location' => 'Room 3']);
        $this->patchJson($url, $new)->assertOk()->assertJsonPath('data.starts_at', '2026-12-02T10:30:00+03:00');
        $this->assertSame('2026-12-02 11:30:00', $interview->fresh()->end_time->toDateTimeString());
        $this->assertSame('for interview', $application->fresh()->status->value);
        $this->assertSame($interview->id, $application->interviews()->sole()->id);
        $this->getJson('/api/v1/application/interviewApplications')->assertOk()
            ->assertJsonFragment(['interview_id' => $interview->id, 'schedule_version' => 1]);
        $this->patchJson($url, $new)->assertConflict();
        $this->assertDatabaseHas('notifications', ['event_key' => "interview:{$interview->id}:1"]);
        $this->assertDatabaseMissing('notifications', ['type' => 'interview_evaluated']);
        Queue::assertPushed(SendInterviewEmailJob::class, 2);
        Queue::assertPushed(SendInterviewEmailJob::class, fn ($job) => $job->recipient === 'applicant'
            && $job->scheduleVersion === 1 && $job->rescheduled && $job->interview->location === 'Room 3');

        $this->travelTo(Carbon::parse('2026-12-02 10:05', 'Asia/Damascus'));
        $this->actingAs($trainer->user, 'api');
        $this->patchJson("/api/v1/application/trainer/{$interview->id}/interview/result", [
            'evaluation' => 80, 'feedback' => $this->feedback(),
        ])->assertBadRequest()->assertJsonPath('data.reason', 'interview_not_started');

        $this->actingAs($hr, 'api');
        $application->update(['status' => 'interviewed']);
        $this->patchJson($url, array_replace($new, ['schedule_version' => 1]))->assertBadRequest();
        $this->actingAs($trainer->user, 'api');
        $this->patchJson($url, $new)->assertForbidden();
    }

    public function test_hr_can_cancel_an_appointment_and_book_it_again_without_duplicate_rows(): void
    {
        $hr = auth('api')->user();
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $application = $this->application($trainer);
        $url = "/api/v1/application/{$application->id}/interview";
        $appointment = ['trainer_id' => $trainer->id, 'time' => '2026-12-02 10:00', 'duration_minutes' => 60, 'location' => 'HQ'];
        $this->postJson($url, $appointment)->assertOk();
        $interview = $application->interviews()->sole();
        $cancel = "$url/{$interview->id}/cancel";

        Queue::fake();
        $this->actingAs($trainer->user, 'api');
        $this->patchJson($cancel, ['schedule_version' => 0])->assertForbidden();
        $this->actingAs($hr, 'api');
        $this->patchJson($cancel, ['schedule_version' => 1])->assertConflict();
        Queue::assertNothingPushed();
        $this->assertNull($interview->fresh()->cancelled_at);

        $this->patchJson($cancel, ['schedule_version' => 0])->assertOk();
        $this->patchJson($cancel, ['schedule_version' => 0])->assertBadRequest();
        $this->assertNotNull($interview->fresh()->cancelled_at);
        $this->assertSame('qualified', $application->fresh()->status->value);
        Queue::assertPushed(SendInterviewEmailJob::class, 1);
        Queue::assertPushed(SendInterviewEmailJob::class, fn ($job) =>
            $job->recipient === 'applicant' && $job->cancelled && $job->scheduleVersion === 1);
        $notification = Notification::where('event_key', "interview:{$interview->id}:1")->sole();
        $this->assertSame([$trainer->user_id], $notification->notified()->pluck('notified_id')->all());
        $this->getJson('/api/v1/application/interviewApplications')->assertOk()->assertJsonCount(0, 'data');

        $this->postJson($url, $appointment)->assertOk();
        $this->getJson('/api/v1/application/interviewApplications')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($trainer->user, 'api');
        $replacement = $application->interviews()->latest('id')->firstOrFail();
        $this->getJson('/api/v1/application/trainer/interview')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $replacement->id);
        $this->travelTo($interview->time);
        $this->patchJson("/api/v1/application/trainer/{$interview->id}/interview/result", [
            'evaluation' => 80, 'feedback' => $this->feedback(),
        ])->assertBadRequest();
    }

    public function test_interview_duration_is_validated_and_persisted(): void
    {
        $trainer = $this->trainer();
        $application = $this->application($trainer);
        $payload = ['trainer_id' => $trainer->id, 'time' => '2026-12-02 09:00', 'location' => 'HQ'];
        $url = "/api/v1/application/{$application->id}/interview";

        $this->postJson($url, $payload, ['Accept-Language' => 'ar'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.duration_minutes.0', __('interview.duration_range', [], 'ar'));

        foreach ([14, 181, 30.5, null] as $duration) {
            $this->postJson($url, $payload + ['duration_minutes' => $duration], ['Accept-Language' => 'ar'])
                ->assertUnprocessable()
                ->assertJsonPath('errors.duration_minutes.0', __('interview.duration_range', [], 'ar'));
        }
        $this->assertSame('qualified', $application->fresh()->status->value);
        $this->assertDatabaseCount('interviews', 0);

        $this->postJson($url, $payload + ['duration_minutes' => 180])
            ->assertOk()->assertJsonPath('data.duration_minutes', 180);
        $this->assertSame('2026-12-02 12:00:00', $application->interviews()->sole()->end_time->toDateTimeString());
    }

    public function test_overlap_uses_both_durations_and_permits_adjacent_interviews(): void
    {
        $trainer = $this->trainer();
        $existing = $this->application($trainer);
        $base = ['trainer_id' => $trainer->id, 'location' => 'HQ'];
        $this->postJson("/api/v1/application/{$existing->id}/interview", $base + [
            'time' => '2026-12-02 10:00', 'duration_minutes' => 180,
        ])->assertOk();

        $candidate = $this->application($trainer);
        $url = "/api/v1/application/{$candidate->id}/interview";
        $this->postJson($url, $base + ['time' => '2026-12-02 12:45', 'duration_minutes' => 15])->assertStatus(400);
        $this->postJson($url, $base + ['time' => '2026-12-02 08:30', 'duration_minutes' => 120])->assertStatus(400);
        $this->postJson($url, $base + ['time' => '2026-12-02 13:00', 'duration_minutes' => 15])
            ->assertOk()->assertJsonPath('data.duration_minutes', 15);

        $next = $this->application($trainer);
        $this->postJson("/api/v1/application/{$next->id}/interview", $base + [
            'time' => '2026-12-02 13:59', 'duration_minutes' => 37,
        ])->assertStatus(400);
        $this->postJson("/api/v1/application/{$next->id}/interview", $base + [
            'time' => '2026-12-02 14:00', 'duration_minutes' => 37,
        ])->assertOk()->assertJsonPath('data.duration_minutes', 37);
    }

    public function test_unassigned_supervisor_cannot_receive_an_interview(): void
    {
        $trainer = $this->trainer();
        $unassigned = $this->trainer();
        $application = $this->application($trainer);
        $this->assertRejectedSupervisor($application, $unassigned);
    }

    public function test_invalid_and_out_of_hours_interview_starts_are_rejected(): void
    {
        $trainer = $this->trainer();
        $application = $this->application($trainer);

        foreach (['2026-12-03 08:29', '2026-12-03 15:01', '2026-12-01 09:00', '2026-12-02 12:00 tomorrow', '2026-02-31 10:00', '2026-12-06T08:30:00+14:00'] as $time) {
            $this->postJson("/api/v1/application/{$application->id}/interview", [
                'trainer_id' => $trainer->id, 'time' => $time, 'duration_minutes' => 60, 'location' => 'HQ',
            ], ['Accept-Language' => 'ar'])->assertUnprocessable()
                ->assertJsonValidationErrors('time');
        }

        $this->assertSame('qualified', $application->fresh()->status->value);
        $this->assertDatabaseCount('interviews', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_deliveries', 0);
        Queue::assertNothingPushed();
    }

    public function test_friday_and_saturday_are_rejected_in_damascus_time(): void
    {
        $trainer = $this->trainer();
        $application = $this->application($trainer);

        foreach (['2026-12-04 10:00', '2026-12-05 10:00', '2026-12-06T00:30:00+14:00'] as $time) {
            $this->postJson("/api/v1/application/{$application->id}/interview", [
                'trainer_id' => $trainer->id, 'time' => $time, 'duration_minutes' => 60, 'location' => 'HQ',
            ])->assertUnprocessable()->assertJsonPath('errors.time.0', __('interview.non_working_day'));
        }

        $this->assertDatabaseMissing('interviews', ['application_id' => $application->id]);
    }

    public function test_working_days_accept_both_inclusive_scheduling_hour_boundaries(): void
    {
        $trainer = $this->trainer();
        foreach (['2026-12-03 15:00:00' => '2026-12-03 15:00:00', '2026-12-06T05:30:00Z' => '2026-12-06 08:30:00'] as $time => $expected) {
            $application = $this->application($trainer);
            $this->postJson("/api/v1/application/{$application->id}/interview", [
                'trainer_id' => $trainer->id, 'time' => $time, 'duration_minutes' => 60, 'location' => 'HQ',
            ])->assertOk();

            $this->assertSame($expected, $application->interviews()->sole()->time->toDateTimeString());
            $this->assertSame('for interview', $application->fresh()->status->value);
        }
    }

    public function test_previous_supervisor_cannot_receive_an_interview_after_reassignment(): void
    {
        $previous = $this->trainer();
        $current = $this->trainer();
        $application = $this->application($previous);
        $application->assigns()->create(['trainer_id' => $current->id, 'status' => 'assigned']);

        $this->assertRejectedSupervisor($application, $previous);

        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => (string) $current->id,
            'time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
            'duration_minutes' => 60,
            'location' => 'HQ',
        ])->assertOk();
        $this->assertSame($current->id, $application->interviews()->firstOrFail()->trainer_id);
        $this->assertSame('for interview', $application->fresh()->status->value);
        Queue::assertPushed(SendInterviewEmailJob::class, 2);
    }

    public function test_qualified_application_without_an_assignment_cannot_be_scheduled(): void
    {
        $trainer = $this->trainer();
        $application = Application::factory()->forProgram($this->recruitmentProgram())
            ->create(['status' => 'qualified']);

        $this->assertRejectedSupervisor($application, $trainer);
    }

    private function assertRejectedSupervisor(Application $application, Trainer $trainer): void
    {
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id,
            'time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
            'duration_minutes' => 60,
            'location' => 'HQ',
        ])->assertStatus(400)->assertJsonPath('message', __('application.application_not_assigned_to_trainer'));

        $this->assertSame('qualified', $application->fresh()->status->value);
        $this->assertSame(0, $application->interviews()->count());
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseCount('notification_deliveries', 0);
        Queue::assertNothingPushed();
    }

    public function test_conflict_for_the_same_supervisor_does_not_change_status_or_send_notifications(): void
    {
        $trainer = $this->trainer();
        $application = $this->application($trainer);
        $other = $this->application($trainer);
        $time = now()->addDay()->setTime(10, 0);
        Interview::create(['application_id' => $other->id, 'trainer_id' => $trainer->id, 'time' => $time, 'location' => 'Other room']);
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $time->copy()->addMinutes(30)->utc()->toIso8601String(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertStatus(400);
        $this->assertSame('qualified', $application->fresh()->status->value);
        $this->assertSame(0, $application->interviews()->count());
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('notification_deliveries', 0);
    }

    public function test_supervisor_sees_own_interviews_across_open_and_closed_registration(): void
    {
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $closed = $this->recruitmentProgram();
        $open = TrainingProgram::factory()->create([
            'application_start_date' => today(), 'application_end_date' => today()->addDays(7),
            'start_date' => today()->addMonths(4), 'end_date' => today()->addMonths(6),
            'status' => 'Open',
        ]);
        $first = $this->application($trainer, $closed);
        $second = $this->application($trainer, $open);
        foreach ([$first, $second] as $index => $application) {
            $this->postJson("/api/v1/application/{$application->id}/interview", [
                'trainer_id' => $trainer->id, 'location' => 'HQ', 'duration_minutes' => 60,
                'time' => now()->addDay()->setTime(10 + $index, 0)->toDateTimeString(),
            ])->assertOk();
        }

        $url = '/api/v1/application/trainer/interview';
        $this->actingAs($trainer->user, 'api');
        $rows = $this->getJson($url)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$first->id, $second->id], collect($rows)->pluck('application.id')->all());

        $other = $this->trainer();
        $other->user->roles()->attach(Role::where('role', 'SUPERVISOR')->firstOrFail());
        $this->actingAs($other->user, 'api')->getJson($url)->assertOk()->assertJsonPath('data', []);
    }

    public function test_supervisor_interview_list_excludes_historical_draft_and_cancelled_records(): void
    {
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        foreach ([
            ['completed_on' => today()],
            ['end_date' => today()->subDay(), 'start_date' => today()->subDays(10)],
            ['archived_at' => now()],
            ['drafted_at' => now()],
            [],
        ] as $attributes) {
            $program = $this->recruitmentProgram();
            $program->forceFill($attributes)->save();
            $application = $this->application($trainer, $program);
            $application->update(['status' => 'for interview']);
            Interview::factory()->for($trainer)->for($application)->create([
                'cancelled_at' => $attributes === [] ? now() : null,
            ]);
        }

        $this->actingAs($trainer->user, 'api')->getJson('/api/v1/application/trainer/interview')
            ->assertOk()->assertJsonPath('data', []);
        $this->assertDatabaseCount('interviews', 5);
    }

    public function test_interview_list_and_result_only_include_an_applicant_summary(): void
    {
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $application = $this->application($trainer);
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id,
            'time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
            'duration_minutes' => 60,
            'location' => 'HQ meeting room',
        ])->assertOk();
        $interview = $application->interviews()->firstOrFail();
        $trainer->job_title = 'Team lead';
        $trainer->save();
        $summary = ['id' => $application->id, 'full_name' => $application->full_name, 'status' => 'for interview'];

        $this->actingAs($trainer->user, 'api');
        $this->getJson('/api/v1/application/trainer/interview')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.application', $summary)
            ->assertJsonPath('data.0.starts_at', '2026-12-02T10:00:00+03:00')
            ->assertJsonPath('data.0.evaluation_context.interviewer_position', 'Team lead')
            ->assertJsonPath('data.0.evaluation_context.university', $application->university)
            ->assertJsonPath('data.0.evaluation_context.specialization', $application->academic_major)
            ->assertJsonPath('data.0.location', 'HQ meeting room');
        $this->getJson("/api/v1/application/{$application->id}")->assertOk();
        $this->travelTo($interview->time);
        $this->patchJson("/api/v1/application/trainer/{$interview->id}/interview/result", [
            'evaluation' => 90,
            'feedback' => $this->feedback(),
        ])->assertOk()->assertJsonPath('data.feedback.interviewer_position', 'Team lead')
            ->assertJsonPath('data.application', array_replace($summary, ['status' => 'interviewed']));
        $this->assertSame('Team lead', $trainer->fresh()->job_title);
    }

    public function test_supervisor_cannot_submit_either_recommendation_before_the_scheduled_start(): void
    {
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $application = $this->application($trainer);
        $start = now()->addDay()->setTime(10, 0);
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $start->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
        $interview = $application->interviews()->sole();
        $write = "/api/v1/application/trainer/{$interview->id}/interview/result";

        $this->actingAs($trainer->user, 'api');
        $this->travelTo($start->copy()->subSecond());
        $accepted = $this->feedback();
        $rejected = array_replace($accepted, ['recommendation' => 'not_accepted']);
        unset($rejected['hosting_entities']);
        foreach ([$accepted, $rejected] as $feedback) {
            $this->patchJson($write, ['evaluation' => 80, 'feedback' => $feedback], ['Accept-Language' => 'ar'])
                ->assertBadRequest()
                ->assertJsonPath('data.reason', 'interview_not_started')
                ->assertJsonPath('message', __('interview.not_started', [], 'ar'));
        }
        $this->assertSame('for interview', $application->fresh()->status->value);
        $this->assertNull($interview->fresh()->evaluation);
        $this->assertNull($interview->fresh()->evaluation_feedback);
        $this->assertDatabaseMissing('notifications', ['type' => 'interview_evaluated']);

        $this->travelTo($start);
        $this->patchJson($write, ['evaluation' => 80, 'feedback' => $accepted])
            ->assertOk()->assertJsonPath('data.application.status', 'interviewed');
        $this->assertDatabaseHas('notifications', ['event_key' => "interview_evaluated:{$interview->id}"]);
    }

    public function test_interview_feedback_is_saved_once_and_hr_can_review_it_before_the_final_decision(): void
    {
        $hr = auth('api')->user();
        $inactiveHr = User::factory()->create(['status' => 'inactive']);
        $inactiveHr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $trainer = $this->trainer();
        $otherTrainer = $this->trainer();
        foreach ([$trainer, $otherTrainer] as $supervisor) {
            $supervisor->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        }
        $application = $this->application($trainer);
        $time = now()->addDay()->setTime(10, 0);
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $time->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
        $interview = $application->interviews()->firstOrFail();
        $read = "/api/v1/application/interviews/{$interview->id}/feedback";
        $write = "/api/v1/application/trainer/{$interview->id}/interview/result";
        $this->getJson($read)->assertNotFound();
        $feedback = array_replace($this->feedback(), ['recommendation' => 'not_accepted']);
        unset($feedback['hosting_entities']);
        $input = ['evaluation' => 0, 'feedback' => $feedback];

        $this->actingAs($otherTrainer->user, 'api');
        $this->patchJson($write, $input)->assertForbidden();

        $this->actingAs($trainer->user, 'api');
        $this->travelTo($time->copy()->addMinute());
        $missingTitle = $input;
        unset($missingTitle['feedback']['interviewer_position']);
        $this->patchJson($write, $missingTitle)->assertUnprocessable()->assertJsonValidationErrors('feedback.interviewer_position');
        $this->assertNull($trainer->fresh()->job_title);
        $incomplete = $feedback;
        unset($incomplete['reason']);
        $this->patchJson($write, ['evaluation' => 0, 'feedback' => $incomplete])
            ->assertUnprocessable()->assertJsonValidationErrors('feedback.reason');
        $this->assertSame('for interview', $application->fresh()->status->value);
        $this->assertDatabaseMissing('notifications', ['type' => 'interview_evaluated']);

        $this->patchJson($write, $input)->assertOk()->assertJsonPath('data.application.status', 'interviewed')
            ->assertJsonPath('data.feedback.reason', $feedback['reason']);
        $this->assertSame($feedback['interviewer_position'], $trainer->fresh()->job_title);
        $this->getJson('/api/v1/application/trainer/interview')->assertOk()
            ->assertJsonPath('data.0.evaluation', '0.00')
            ->assertJsonPath('data.0.feedback.recommendation', 'not_accepted')
            ->assertJsonPath('data.0.feedback.strengths', $feedback['strengths']);
        $this->actingAs($otherTrainer->user, 'api')->getJson('/api/v1/application/trainer/interview')
            ->assertOk()->assertJsonPath('data', []);
        $this->actingAs($trainer->user, 'api');
        $this->patchJson($write, $input)->assertBadRequest();
        $this->getJson($read)->assertForbidden();
        $notification = Notification::where('event_key', "interview_evaluated:{$interview->id}")->sole();
        $this->assertSame([$hr->id], $notification->notified()->pluck('notified_id')->all());
        $this->assertEquals([
            'interview_id' => $interview->id,
            'training_program_id' => $application->training_program_id,
        ], $notification->metadata);

        // HR reads the saved details even if an applicant's profile is later corrected.
        $trainer->job_title = 'New title';
        $trainer->save();
        $originalName = $application->full_name;
        $application->update(['full_name' => 'Corrected name']);
        $this->actingAs($hr, 'api');
        $this->assertAuditRollback(fn () => $this->getJson($read));
        $response = $this->getJson($read)->assertOk()
            ->assertJsonPath('data.evaluation', '0.00')
            ->assertJsonPath('data.feedback.interviewer_name', $trainer->user->name)
            ->assertJsonPath('data.feedback.department', $trainer->department->name)
            ->assertJsonPath('data.feedback.interviewer_position', $feedback['interviewer_position'])
            ->assertJsonPath('data.feedback.applicant_name', $originalName)
            ->assertJsonPath('data.feedback.interview_date', $time->toDateString())
            ->assertJsonPath('data.feedback.recommendation', 'not_accepted')
            ->assertJsonPath('data.feedback.reason', $feedback['reason'])
            ->assertJsonPath('data.feedback.hosting_entities', [])
            ->assertJsonPath('data.interview_note', null);
        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'view', 'resource_type' => 'interview', 'resource_id' => $interview->id, 'actor_id' => $hr->id,
        ]);
        $this->getJson('/api/v1/application/interviewApplications')->assertOk()->assertJsonPath('data.0.interview_id', $interview->id);
        $this->getJson("/api/v1/application/acceptOrRejectApplicant/{$application->id}/accepted")->assertOk();
        $this->assertSame('accepted', $application->fresh()->status->value);
        $this->getJson($read)->assertOk()->assertJsonPath('data.feedback.recommendation', 'not_accepted');
    }

    public function test_hr_can_still_read_a_rating_and_note_saved_before_the_evaluation_form(): void
    {
        $trainer = $this->trainer();
        $application = $this->application($trainer);
        $interview = Interview::create([
            'application_id' => $application->id,
            'trainer_id' => $trainer->id,
            'time' => now()->subDay(),
            'location' => 'HQ',
            'evaluation' => 80,
            'interview_note' => 'Prior interview notes',
        ]);

        $this->getJson("/api/v1/application/interviews/{$interview->id}/feedback")->assertOk()
            ->assertJsonPath('data.evaluation', '80.00')
            ->assertJsonPath('data.feedback', null)
            ->assertJsonPath('data.interview_note', 'Prior interview notes');
    }

    public function test_incomplete_or_conflicting_forms_leave_the_interview_pending(): void
    {
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $application = $this->application($trainer);
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => now()->addDay()->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
        $interview = $application->interviews()->firstOrFail();
        $write = "/api/v1/application/trainer/{$interview->id}/interview/result";
        $this->actingAs($trainer->user, 'api');
        $this->patchJson($write, ['evaluation' => 80])->assertUnprocessable()->assertJsonValidationErrors('feedback');
        $this->patchJson($write, ['evaluation' => 100.01, 'feedback' => $this->feedback()])
            ->assertUnprocessable()->assertJsonValidationErrors('evaluation');
        $this->patchJson($write, ['evaluation' => 80, 'feedback' => $this->feedback() + ['tour_all_units' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors('feedback.hosting_entities');
        $feedback = $this->feedback();
        unset($feedback['hosting_entities']);
        $this->patchJson($write, ['evaluation' => 80, 'feedback' => $feedback])->assertUnprocessable()
            ->assertJsonValidationErrors('feedback.hosting_entities');
        $this->assertNull($interview->fresh()->evaluation_feedback);
        $this->assertSame('for interview', $application->fresh()->status->value);
        $this->assertDatabaseMissing('notifications', ['type' => 'interview_evaluated']);

        $this->travelTo($interview->time);
        $trainer->job_title = 'Engineer';
        $trainer->save();
        unset($feedback['interviewer_position']);
        $this->patchJson($write, ['evaluation' => 80.25, 'feedback' => $feedback + ['tour_all_units' => true]])->assertOk();
        $this->assertSame('80.25', $interview->fresh()->evaluation);
        $this->assertSame('Engineer', $interview->fresh()->evaluation_feedback['interviewer_position']);
        $this->assertTrue($interview->fresh()->evaluation_feedback['tour_all_units']);
        $this->assertSame([], $interview->fresh()->evaluation_feedback['hosting_entities']);
    }

    public function test_different_supervisors_can_have_the_same_appointment_time(): void
    {
        $trainer = $this->trainer();
        $otherTrainer = $this->trainer();
        $application = $this->application($trainer);
        $other = $this->application($otherTrainer);
        $time = now()->addDay()->setTime(10, 0)->toDateTimeString();
        Interview::create(['application_id' => $other->id, 'trainer_id' => $otherTrainer->id, 'time' => $time, 'location' => 'Other room']);
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $time, 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
    }

    public function test_evaluated_interview_releases_the_supervisors_time_slot(): void
    {
        $hr = auth('api')->user();
        $trainer = $this->trainer();
        $trainer->user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $first = $this->application($trainer);
        $second = $this->application($trainer);
        $slot = now()->addDay()->setTime(10, 0);

        $this->postJson("/api/v1/application/{$first->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $slot->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
        $interview = $first->interviews()->sole();

        $this->postJson("/api/v1/application/{$second->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $slot->copy()->addMinutes(30)->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertStatus(400);
        $this->assertSame('qualified', $second->fresh()->status->value);

        $this->actingAs($trainer->user, 'api');
        $this->travelTo($slot);
        $this->patchJson("/api/v1/application/trainer/{$interview->id}/interview/result", [
            'evaluation' => 85,
            'feedback' => $this->feedback(),
        ])->assertOk();

        $this->actingAs($hr, 'api');
        $this->postJson("/api/v1/application/{$second->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $slot->copy()->addMinutes(30)->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
        $this->assertSame('for interview', $second->fresh()->status->value);
        $this->assertSame(1, $second->interviews()->count());
    }

    public function test_rejected_application_releases_the_supervisors_time_slot(): void
    {
        Mail::fake();
        $trainer = $this->trainer();
        $first = $this->application($trainer);
        $second = $this->application($trainer);
        $slot = now()->addDay()->setTime(10, 0);

        $this->postJson("/api/v1/application/{$first->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $slot->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();

        $this->getJson("/api/v1/application/acceptOrRejectApplicant/{$first->id}/rejected")->assertOk();
        $this->assertSame('rejected', $first->fresh()->status->value);

        $this->postJson("/api/v1/application/{$second->id}/interview", [
            'trainer_id' => $trainer->id, 'time' => $slot->copy()->addMinutes(30)->toDateTimeString(), 'duration_minutes' => 60, 'location' => 'HQ',
        ])->assertOk();
        $this->assertSame('for interview', $second->fresh()->status->value);
        $this->assertSame(1, $second->interviews()->count());
    }

    public function test_interview_email_dispatch_failure_does_not_undo_appointment_or_skip_other_recipient(): void
    {
        Bus::shouldReceive('dispatch')
            ->once()
            ->with(Mockery::on(fn ($job) => $job instanceof SendInterviewEmailJob && $job->recipient === 'applicant'))
            ->andThrow(new RuntimeException('Queue unavailable'));
        Bus::shouldReceive('dispatch')
            ->once()
            ->with(Mockery::on(fn ($job) => $job instanceof SendInterviewEmailJob && $job->recipient === 'supervisor'));
        Bus::shouldReceive('dispatch')
            ->zeroOrMoreTimes()
            ->with(Mockery::type(DeliverInboxPush::class));

        $trainer = $this->trainer();
        $application = $this->application($trainer);
        $this->postJson("/api/v1/application/{$application->id}/interview", [
            'trainer_id' => $trainer->id,
            'time' => now()->addDay()->setTime(10, 0)->toDateTimeString(),
            'duration_minutes' => 60,
            'location' => 'HQ meeting room',
        ])->assertOk();

        $this->assertSame('for interview', $application->fresh()->status->value);
        $this->assertSame(1, $application->interviews()->count());
        $this->assertDatabaseHas('notifications', ['type' => 'interview']);
    }

    public function test_scheduling_and_rescheduling_persists_valid_coordinates_and_rejects_invalid_ones(): void
    {
        $trainer = $this->trainer();
        $application = $this->application($trainer);
        $url = "/api/v1/application/{$application->id}/interview";
        $base = [
            'trainer_id' => $trainer->id,
            'time' => '2026-12-02 10:00',
            'duration_minutes' => 60,
            'location' => 'Syriatel HQ',
        ];

        $this->postJson($url, $base + ['latitude' => 33.5138])->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->postJson($url, $base + ['latitude' => 91, 'longitude' => 36.2765])->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->postJson($url, $base + ['latitude' => 33.5138, 'longitude' => 181])->assertUnprocessable()->assertJsonValidationErrors('longitude');

        $this->postJson($url, $base + ['latitude' => 33.5138123, 'longitude' => 36.2765456])
            ->assertOk()
            ->assertJsonPath('data.latitude', 33.5138123)
            ->assertJsonPath('data.longitude', 36.2765456)
            ->assertJsonPath('data.google_maps_url', 'https://www.google.com/maps/search/?api=1&query=33.5138123,36.2765456');

        $interview = $application->interviews()->sole();
        $this->getJson('/api/v1/application/interviewApplications')->assertOk()
            ->assertJsonFragment([
                'interview_id' => $interview->id,
                'latitude' => 33.5138123,
                'longitude' => 36.2765456,
                'google_maps_url' => 'https://www.google.com/maps/search/?api=1&query=33.5138123,36.2765456',
            ]);

        Queue::fake();
        $this->patchJson("{$url}/{$interview->id}", $base + [
            'schedule_version' => 0,
            'latitude' => 33.5200,
            'longitude' => 36.2800,
        ])->assertOk()
            ->assertJsonPath('data.latitude', 33.52)
            ->assertJsonPath('data.longitude', 36.28);
        $this->assertSame(1, $interview->fresh()->schedule_version);
        Queue::assertPushed(SendInterviewEmailJob::class, 2);

        $this->patchJson("{$url}/{$interview->id}", $base + [
            'schedule_version' => 1,
            'latitude' => null,
            'longitude' => null,
        ])->assertOk()
            ->assertJsonPath('data.latitude', null)
            ->assertJsonPath('data.longitude', null)
            ->assertJsonPath('data.google_maps_url', null);
        $this->assertNull($interview->fresh()->latitude);
        $this->assertNull($interview->fresh()->longitude);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\FormQuestionType;
use App\Enums\SurveyParticipationStatus;
use App\Enums\SurveyStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\DeliverInboxPush;
use App\Models\Application;
use App\Models\Department;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Survey;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Notification\InboxPushDelivery;
use App\Services\Surveys\SurveyLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Tests\TestCase;

class SurveyLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        Bus::fake([DeliverInboxPush::class]);
    }

    public function test_scheduler_opens_once_with_a_cohort_announcement_and_closes_at_the_extended_deadline(): void
    {
        $survey = $this->draft(['duration_value' => 2]);
        $trainee = $this->enroll($survey->trainingProgram);
        $this->enroll(TrainingProgram::factory()->create(['application_end_date' => today()->subDays(3), 'start_date' => today()->subDay(), 'end_date' => today()->addWeek()]));
        $this->freezeSecond();
        $lifecycle = app(SurveyLifecycle::class);
        $opens = now()->addHour();
        $scheduled = $lifecycle->publish($survey->id, [
            'expected_revision' => 1,
            'start_mode' => 'scheduled',
            'opens_at' => $opens->clone()->utc()->toIso8601String(),
        ]);
        $this->assertSame(SurveyStatus::SCHEDULED, $scheduled->status);
        $this->assertTrue($scheduled->opens_at->equalTo($opens));
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->assertDatabaseCount('announcements', 0);

        $this->travelTo($opens);
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $survey->refresh();
        $this->assertSame(SurveyStatus::OPEN, $survey->status);
        $this->assertSame([$trainee->user_id], $survey->recipients()->pluck('user_id')->all());
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseHas('announcements', ['survey_id' => $survey->id, 'training_program_id' => $survey->training_program_id]);
        $this->assertDatabaseCount('notification_deliveries', 1);
        $notification = Notification::where('event_key', 'survey_published:'.$survey->id)->sole();
        $this->assertSame($survey->id, $notification->metadata['survey_id']);
        $trainee->user->deviceTokens()->create(['token' => 'survey-device', 'platform' => 'web', 'last_used_at' => now()]);
        $this->mock(Messaging::class, function ($mock) use ($survey) {
            $mock->shouldReceive('sendMulticast')->once()->withArgs(fn (array $message, array $tokens) => $tokens === ['survey-device']
                && $message['data']['type'] === Notification::SURVEY_PUBLISHED
                && $message['data']['survey_id'] === (string) $survey->id
                && $message['data']['inbox_path'] === '/trainee/surveys/'.$survey->id
                && ! isset($message['notification'])
            )->andReturn(MulticastSendReport::withItems([
                SendReport::success(MessageTarget::with('token', 'survey-device'), []),
            ]));
        });
        $this->artisan('notifications:deliver')->assertSuccessful();

        $deadline = $survey->closes_at->addHour();
        $lifecycle->extendDeadline($survey->id, $deadline->toIso8601String());
        $this->travelTo($survey->closes_at);
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->assertSame(SurveyStatus::OPEN, $survey->refresh()->status);
        $this->travelTo($deadline);
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->assertSame(SurveyStatus::CLOSED, $survey->refresh()->status);
        $this->actingAs($trainee->user, 'api')->getJson('/api/v1/announcement/traineeAnnouncements')
            ->assertOk()->assertJsonPath('data.0.survey_status', 'closed')
            ->assertJsonPath('data.0.survey_path', '/trainee/surveys/'.$survey->id);

        $this->actingAs($survey->creator, 'api')
            ->putJson('/api/v1/announcement/'.$survey->announcement->id, ['title' => 'Edit', 'description' => 'New body'])
            ->assertConflict();
        $this->deleteJson('/api/v1/announcement/'.$survey->announcement->id)->assertConflict();
    }

    public function test_daily_reminders_are_grouped_and_idempotent_and_queued_push_stops_on_submission(): void
    {
        $survey = $this->draft(['duration_value' => 72]);
        $pending = $this->enroll($survey->trainingProgram);
        $draft = $this->enroll($survey->trainingProgram);
        $submitted = $this->enroll($survey->trainingProgram);
        $inactive = $this->enroll($survey->trainingProgram);
        $survey = $this->open($survey);
        $survey->recipients()->where('trainee_id', $draft->id)->update(['participation_status' => SurveyParticipationStatus::DRAFT]);
        $survey->recipients()->where('trainee_id', $submitted->id)->update(['participation_status' => SurveyParticipationStatus::SUBMITTED]);
        $inactive->user->update(['status' => UserStatus::INACTIVE]);

        $this->travelTo($survey->opens_at->addHours(24));
        $this->artisan('surveys:send-reminders')->assertSuccessful();
        $this->artisan('surveys:send-reminders')->assertSuccessful();
        $this->assertDatabaseCount('survey_reminder_logs', 2);
        $this->assertDatabaseHas('notifications', ['event_key' => "survey_reminder:$survey->id:d1:pending"]);
        $draftNotification = Notification::where('event_key', "survey_reminder:$survey->id:d1:draft")->sole();
        $this->assertSame($draft->user_id, $draftNotification->notified()->sole()->notified_id);
        $this->assertDatabaseHas('survey_recipients', ['trainee_id' => $pending->id, 'reminder_count' => 1]);
        $this->assertDatabaseHas('survey_recipients', ['trainee_id' => $submitted->id, 'reminder_count' => 0]);
        $this->assertDatabaseHas('survey_recipients', ['trainee_id' => $inactive->id, 'participation_status' => 'excluded']);

        $survey->recipients()->where('trainee_id', $draft->id)->update(['participation_status' => SurveyParticipationStatus::SUBMITTED]);
        $delivery = DB::table('notification_deliveries')->where('notified_id', $draftNotification->notified()->sole()->id)->sole();
        app(InboxPushDelivery::class)->deliver($delivery->id);
        $this->assertDatabaseHas('notification_deliveries', ['id' => $delivery->id, 'outcome' => 'cancelled']);
    }

    public function test_short_window_closing_alert_and_late_enrollment_do_not_duplicate(): void
    {
        $survey = $this->draft(['duration_value' => 6, 'include_late_joiners' => true]);
        $this->enroll($survey->trainingProgram);
        $survey = $this->open($survey);
        $late = $this->enroll($survey->trainingProgram);
        $this->travelTo($survey->opens_at->addHours(3));
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->artisan('surveys:lifecycle')->assertSuccessful();
        $this->assertDatabaseCount('announcements', 1);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('notification_deliveries', 2);
        $this->assertDatabaseHas('survey_recipients', ['survey_id' => $survey->id, 'trainee_id' => $late->id]);
        $this->artisan('surveys:send-reminders')->assertSuccessful();
        $this->assertDatabaseCount('survey_reminder_logs', 0);

        $this->travelTo($survey->closes_at->subHours(2));
        $this->artisan('surveys:send-reminders')->assertSuccessful();
        $this->artisan('surveys:send-reminders')->assertSuccessful();
        $this->assertDatabaseCount('survey_reminder_logs', 2);
        $this->assertDatabaseHas('notifications', ['event_key' => 'survey_closing_soon:'.$survey->id.':'.$survey->closes_at->getTimestamp()]);
        $this->assertNotNull($survey->refresh()->closing_reminder_sent_at);

        $previous = Notification::where('type', Notification::SURVEY_CLOSING_SOON)->sole();
        $delivery = DB::table('notification_deliveries')->where('notified_id', $previous->notified()->firstOrFail()->id)->sole();
        $extended = app(SurveyLifecycle::class)->extendDeadline($survey->id, $survey->closes_at->addHours(3)->toIso8601String());
        app(InboxPushDelivery::class)->deliver($delivery->id);
        $this->assertDatabaseHas('notification_deliveries', ['id' => $delivery->id, 'outcome' => 'cancelled']);
        $this->travelTo($extended->closes_at->subHours(2));
        $this->artisan('surveys:send-reminders')->assertSuccessful();
        $this->artisan('surveys:send-reminders')->assertSuccessful();
        $this->assertDatabaseCount('survey_reminder_logs', 4);
        $this->assertDatabaseHas('notifications', ['event_key' => 'survey_closing_soon:'.$survey->id.':'.$extended->closes_at->getTimestamp()]);

        $closed = app(SurveyLifecycle::class)->close($survey->id);
        $this->assertSame(SurveyStatus::CLOSED, $closed->status);
        $this->assertTrue($closed->closes_at->equalTo($closed->closed_early_at));
        $this->assertSame(SurveyStatus::ARCHIVED, app(SurveyLifecycle::class)->archive($closed->id)->status);
    }

    public function test_archived_program_survey_drafts_are_readable_and_cannot_be_published_or_scheduled(): void
    {
        $survey = $this->draft(['include_completed_trainees' => true]);
        $this->enroll($survey->trainingProgram);
        TrainingProgram::whereKey($survey->training_program_id)->update([
            'completed_on' => today(TrainingProgram::TIMEZONE)->subDays(8)->toDateString(),
            'archived_at' => now(),
        ]);

        $url = '/api/v1/hr/surveys/'.$survey->id;
        $this->actingAs($survey->creator, 'api')->getJson($url)
            ->assertOk()->assertJsonPath('data.status', 'draft');
        foreach ([
            ['start_mode' => 'now'],
            ['start_mode' => 'scheduled', 'opens_at' => now()->addHour()->toIso8601String()],
        ] as $data) {
            $this->postJson($url.'/publish', $data + ['expected_revision' => $survey->revision])
                ->assertConflict()->assertJsonPath('code', 'PROGRAM_ARCHIVED');
        }

        $this->assertSame(SurveyStatus::DRAFT, $survey->fresh()->status);
        $this->assertDatabaseCount('survey_recipients', 0);
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_operational_hr_survey_list_uses_existing_program_eligibility(): void
    {
        $this->travelTo(today()->setTime(12, 0));
        $first = $this->draft([]);
        $second = $this->draft([]);
        $completed = $this->draft(['include_completed_trainees' => true]);
        $completed->trainingProgram->forceFill(['completed_on' => today()])->save();
        $ordinary = $this->draft([]);
        $ordinary->update(['training_program_id' => $completed->training_program_id]);
        $archived = $this->draft(['include_completed_trainees' => true]);
        $archived->trainingProgram->forceFill(['archived_at' => now()])->save();
        $future = $this->draft([]);
        $future->trainingProgram->forceFill(['start_date' => today()->addDays(2)])->save();

        $path = '/api/v1/hr/current/surveys';
        $this->actingAs($this->userWithRole(UserRole::TRAINER), 'api')->getJson($path)->assertForbidden();
        $list = $this->actingAs($this->userWithRole(UserRole::TRAINING_TEAM), 'api')
            ->getJson("$path?status=draft&training_program_id={$archived->training_program_id}", [
                'X-Training-Program' => (string) $archived->training_program_id,
            ])->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$first->id, $second->id, $completed->id], array_column($list, 'id'));
        $this->getJson("/api/v1/hr/historical-records/{$archived->training_program_id}/surveys")
            ->assertOk()->assertJsonPath('data.0.id', $archived->id);
    }

    private function draft(array $attributes): Survey
    {
        $hr = $this->userWithRole(UserRole::TRAINING_TEAM);
        $survey = Survey::create($attributes + [
            'created_by' => $hr->id,
            'training_program_id' => TrainingProgram::factory()->create(['application_end_date' => today()->subDays(3), 'start_date' => today()->subDay(), 'end_date' => today()->addWeek()])->id,
            'title' => 'Training feedback',
        ]);
        $survey->questions()->create([
            'prompt' => 'How can we improve?',
            'type' => FormQuestionType::Text,
            'display_order' => 1,
            'max_length' => 500,
        ]);

        return $survey;
    }

    private function open(Survey $survey): Survey
    {
        $this->freezeSecond();

        return app(SurveyLifecycle::class)->publish($survey->id, ['expected_revision' => 1, 'start_mode' => 'now']);
    }

    private function enroll(TrainingProgram $program): Trainee
    {
        $user = $this->userWithRole(UserRole::TRAINEE);
        $application = Application::factory()->forProgram($program)->create(['status' => ApplicationStatus::ACTIVE]);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->forUser($this->userWithRole(UserRole::TRAINER))->forDepartment($department)->create();

        return Trainee::factory()->create([
            'user_id' => $user->id,
            'application_id' => $application->id,
            'trainer_id' => $trainer->id,
            'department_id' => $department->id,
        ]);
    }

    private function userWithRole(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));

        return $user;
    }
}

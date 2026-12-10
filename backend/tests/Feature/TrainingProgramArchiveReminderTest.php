<?php

namespace Tests\Feature;

use App\Enums\SurveyStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Survey;
use App\Models\TrainingProgram;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TrainingProgramArchiveReminderTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'training-programs:remind-hr-to-archive';

    private const TYPE = 'training_program_archive_reminder';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_reminder_uses_the_damascus_due_date_and_effective_completion(): void
    {
        $hr = $this->user(UserRole::TRAINING_TEAM);
        $this->user(UserRole::TRAINER);
        $this->user(UserRole::TRAINING_TEAM, UserStatus::INACTIVE);
        $scheduled = $this->program();
        $legacy = $this->program(['end_date' => '2030-02-28', 'completed_on' => '2030-01-01']);
        $undue = $this->program(['completed_on' => '2030-01-02']);
        $survey = Survey::create([
            'training_program_id' => $legacy->id,
            'created_by' => $hr->id,
            'title' => 'Cohort follow-up',
            'status' => SurveyStatus::OPEN,
        ]);

        $this->travelTo(CarbonImmutable::parse('2030-01-30 20:59:59', 'UTC'));
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);

        $this->travelTo(CarbonImmutable::parse('2030-01-30 21:00:00', 'UTC'));
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertDatabaseCount('notifications', 2);
        foreach ([$scheduled, $legacy] as $program) {
            $notification = Notification::where('event_key', self::TYPE.':'.$program->id)->sole();
            $this->assertSame(self::TYPE, $notification->type);
            $this->assertSame([
                'training_program_id' => $program->id,
                'record_type' => 'training_program',
                'record_id' => $program->id,
            ], $notification->metadata);
            $this->assertSame([$hr->id], $notification->notified()->pluck('notified_id')->all());
            $this->assertNull($program->fresh()->archived_at);
        }
        $this->assertSame(SurveyStatus::OPEN, $survey->fresh()->status);

        $this->travelTo(CarbonImmutable::parse('2030-02-01', TrainingProgram::TIMEZONE));
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertDatabaseHas('notifications', ['event_key' => self::TYPE.':'.$undue->id]);
    }

    public function test_scheduler_catches_up_overdue_programs_and_skips_archived_programs_and_drafts(): void
    {
        $this->user(UserRole::TRAINING_TEAM);
        $old = $this->program(['start_date' => '2029-09-01', 'completed_on' => '2029-10-01']);
        $recent = $this->program();
        $this->program(['archived_at' => '2030-01-09']);
        $this->program(['drafted_at' => '2029-08-01']);
        $this->travelTo(CarbonImmutable::parse('2030-02-05', TrainingProgram::TIMEZONE));

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2030-02-12', TrainingProgram::TIMEZONE));
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseHas('notifications', ['event_key' => self::TYPE.':'.$old->id]);
        $this->assertDatabaseHas('notifications', ['event_key' => self::TYPE.':'.$recent->id]);
    }

    public function test_scheduler_retries_and_later_archive_cycles_preserve_the_original_reminder(): void
    {
        $program = $this->program();
        $this->travelTo(CarbonImmutable::parse('2030-01-31', TrainingProgram::TIMEZONE));
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);

        $hr = $this->user(UserRole::TRAINING_TEAM);
        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->artisan(self::COMMAND)->assertSuccessful();

        $this->user(UserRole::TRAINING_TEAM);
        foreach ([now(), null, now(), null] as $archiveDate) {
            $program->forceFill(['archived_at' => $archiveDate])->save();
            $this->artisan(self::COMMAND)->assertSuccessful();
        }

        $notification = Notification::where('event_key', self::TYPE.':'.$program->id)->sole();
        $this->assertSame([$hr->id], $notification->notified()->pluck('notified_id')->all());
        $this->assertDatabaseCount('notification_deliveries', 1);
    }

    private function program(array $attributes = []): TrainingProgram
    {
        return TrainingProgram::factory()->create(array_replace([
            'application_start_date' => '2029-08-01',
            'application_end_date' => '2029-08-31',
            'start_date' => '2029-09-01',
            'end_date' => '2029-12-31',
        ], $attributes));
    }

    private function user(UserRole $role, UserStatus $status = UserStatus::ACTIVE): User
    {
        $user = User::factory()->create(['status' => $status]);
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));

        return $user;
    }
}

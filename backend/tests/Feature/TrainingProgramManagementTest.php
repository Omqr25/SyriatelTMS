<?php

namespace Tests\Feature;

use App\Enums\CertificateState;
use App\Enums\EvaluationRequestStatus;
use App\Enums\SurveyStatus;
use App\Enums\TaskStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserStatus;
use App\Enums\VacationRequestStatus;
use App\Jobs\CloseTrainingApplicationsJob;
use App\Jobs\CompleteTraineesJob;
use App\Jobs\OpenTrainingApplicationsJob;
use App\Mail\ProgramDatesChangedMail;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\Department;
use App\Models\Evaluation;
use App\Models\Milestone;
use App\Models\Notification;
use App\Models\Program;
use App\Models\ReevaluationRequest;
use App\Models\Role;
use App\Models\Survey;
use App\Models\Task;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Models\VacationRequest;
use App\Services\Training\TrainingProgramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TrainingProgramManagementTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/training_program';

    private const FIELDS = [
        'name' => 'Winter Training', 'application_start_date' => '2030-01-10', 'application_end_date' => '2030-01-20',
        'start_date' => '2030-02-01', 'end_date' => '2030-02-28',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('test-secret-', 8), 'app.key' => str_repeat('a', 32)]);
        $this->travelTo(Carbon::parse('2030-01-01'));
        Queue::fake();
        Mail::fake();
    }

    private function login(string $role = 'HR', bool $admin = false): User
    {
        $user = User::factory()->create(['training_program_admin' => $admin]);
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
        $this->actingAs($user, 'api');

        return $user;
    }

    public function test_calendar_rejects_past_dates_on_create_and_update_in_damascus(): void
    {
        $this->login('HR', true);
        $this->travelTo(Carbon::parse('2030-01-01 22:30:00', 'UTC'));
        // Damascus has already crossed midnight while UTC is still January 1.
        foreach (array_diff(array_keys(self::FIELDS), ['name']) as $field) {
            $this->postJson(self::API, array_replace(self::FIELDS, [$field => '2030-01-01']))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $program = $this->createProgram();
        foreach (array_diff(array_keys(self::FIELDS), ['name']) as $field) {
            $this->putJson(self::API.'/'.$program->id, [$field => '2030-01-01'])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertSame('2030-02-01', $program->fresh()->start_date->toDateString());
        $this->putJson(self::API.'/'.$program->id, ['application_start_date' => '2030-01-02'])
            ->assertOk();
    }

    private function advanceToArchiveReview(): void
    {
        // The January-to-March interval exceeds the account inactivity window.
        $actor = auth('api')->user();
        $this->travelTo(Carbon::parse('2030-02-15', TrainingProgram::TIMEZONE));
        $this->postJson('/api/v1/auth/login', ['email' => $actor->email, 'password' => '12345678'])->assertOk();
        $actor->refresh();
        $this->travelTo(Carbon::parse('2030-03-08', TrainingProgram::TIMEZONE));
    }

    private function createProgram(array $overrides = []): TrainingProgram
    {
        $id = $this->postJson(self::API, array_replace(self::FIELDS, $overrides))->assertCreated()->json('data.0.id');

        return TrainingProgram::findOrFail($id);
    }

    public function test_hr_can_edit_and_conditionally_delete_without_a_separate_grant(): void
    {
        $this->postJson(self::API, self::FIELDS)->assertUnauthorized();
        $this->putJson(self::API.'/1', ['name' => 'Different'])->assertUnauthorized();
        $this->deleteJson(self::API.'/1')->assertUnauthorized();

        $this->login();
        $this->postJson(self::API, self::FIELDS)->assertCreated()
            ->assertJsonPath('data.0.has_applicants', false)
            ->assertJsonPath('data.0.delete_block', null);
        $program = TrainingProgram::sole();
        $url = self::API.'/'.$program->id;
        $this->getJson(self::API.'/management/list')->assertOk()
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.can_archive', true)
            ->assertJsonPath('data.programs.0.delete_block', null);
        $this->getJson(self::API)->assertOk()->assertJsonMissingPath('data.0.delete_block');
        $this->putJson($url, ['name' => 'Different'])->assertOk()->assertJsonPath('data.name', 'Different');

        foreach (['SUPERVISOR', 'TRAINEE'] as $role) {
            $this->login($role, admin: true);
            $this->getJson(self::API.'/management/list')->assertForbidden();
            $this->postJson(self::API, self::FIELDS)->assertForbidden();
            $this->putJson($url, ['name' => 'Other'])->assertForbidden();
            $this->deleteJson($url)->assertForbidden();
            $this->getJson($url.'/archive-readiness')->assertForbidden();
            $this->postJson($url.'/archive')->assertForbidden();
            $this->postJson($url.'/restore')->assertForbidden();
        }

        $this->login();
        $this->deleteJson($url, ['expected_revision' => 2])->assertOk();
    }

    public function test_create_and_partial_update_enforce_dates_normalized_duplicates_and_both_overlap_rules(): void
    {
        $this->login();
        $this->postJson(self::API, [])->assertUnprocessable()->assertJsonValidationErrors(array_keys(self::FIELDS));
        $program = $this->createProgram(['name' => '  Winter   Training ']);
        $this->assertSame('Winter Training', $program->name);
        $url = self::API.'/'.$program->id;
        $this->postJson(self::API, array_replace(self::FIELDS, ['name' => 'WINTER  training']))->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson(self::API, array_replace(self::FIELDS, ['name' => 'Other']))->assertUnprocessable()->assertJsonValidationErrors('application_start_date');
        $this->putJson($url, ['start_date' => '2030-01-20'])->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->putJson($url, ['end_date' => '2030-01-31'])->assertUnprocessable()->assertJsonValidationErrors('end_date');
        $this->putJson($url, ['application_start_date' => '2030-01-21'])->assertUnprocessable()->assertJsonValidationErrors('application_end_date');
        $next = $this->createProgram([
            'application_start_date' => '2030-01-21', 'application_end_date' => '2030-01-31',
            'start_date' => '2030-03-01', 'end_date' => '2030-03-31',
        ]);
        $this->putJson(self::API.'/'.$next->id, ['start_date' => '2030-02-28'])->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertDatabaseCount('training_program_audits', 2);
    }

    public function test_a_second_program_cannot_be_created_or_published_during_an_active_training_period(): void
    {
        $this->login();
        $active = $this->createProgram();
        $this->travelTo(Carbon::parse('2030-02-05', TrainingProgram::TIMEZONE));
        $this->assertSame('in_progress', $active->phase());
        $overlap = array_replace(self::FIELDS, [
            'name' => 'Second cohort', 'application_start_date' => '2030-02-05',
            'application_end_date' => '2030-02-05', 'start_date' => '2030-02-06',
        ]);
        $this->postJson(self::API, $overlap)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $draft = $this->createProgram($overlap + ['draft' => true]);
        $this->postJson(self::API.'/'.$draft->id.'/restore', ['expected_revision' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertTrue($draft->fresh()->isDraft());
        $this->assertSame(1, TrainingProgram::visible()->count());
    }

    public function test_adjacent_programs_never_run_together_at_the_damascus_date_boundary(): void
    {
        $this->login();
        $first = $this->createProgram();
        $nextDates = [
            'name' => 'Next cohort', 'application_start_date' => '2030-01-21',
            'application_end_date' => '2030-01-31', 'start_date' => '2030-02-28',
            'end_date' => '2030-03-31',
        ];
        $this->postJson(self::API, $nextDates)->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $next = $this->createProgram(array_replace($nextDates, ['start_date' => '2030-03-01']));

        $this->travelTo(Carbon::parse('2030-02-28 20:59:59', 'UTC'));
        $this->assertSame('in_progress', $first->phase());
        $this->assertSame('registration_closed', $next->phase());
        $this->assertSame($first->id, app(TrainingProgramService::class)->currentTrainingProgram()?->id);
        $this->getJson('/api/v1/hr/current/announcements')
            ->assertOk()->assertJsonPath('sending_context.program.id', $first->id);

        $this->travelTo(Carbon::parse('2030-02-28 21:00:00', 'UTC'));
        $this->assertSame('completed', $first->phase());
        $this->assertSame('in_progress', $next->phase());
        $this->assertSame($next->id, app(TrainingProgramService::class)->currentTrainingProgram()?->id);
        $this->getJson('/api/v1/hr/current/announcements')
            ->assertOk()->assertJsonPath('sending_context.program.id', $next->id);
    }

    public function test_training_start_is_limited_to_the_end_of_the_second_future_calendar_year(): void
    {
        $this->travelTo(Carbon::parse('2029-12-31 21:00:00', 'UTC'));
        $this->login();
        $this->getJson(self::API.'/management/list')->assertOk()->assertJsonPath('data.latest_start_date', '2032-12-31');

        $outside = ['start_date' => '2033-01-01', 'end_date' => '2033-01-31'];
        $fields = array_replace(self::FIELDS, $outside);
        $this->postJson(self::API, $fields, ['Accept-Language' => 'en'])->assertUnprocessable()
            ->assertJsonPath('errors.start_date.0', 'Training must start on or before 2032-12-31.');
        $this->postJson(self::API, $fields + ['draft' => true], ['Accept-Language' => 'ar'])->assertUnprocessable()
            ->assertJsonPath('errors.start_date.0', 'آخر تاريخ مسموح لبدء التدريب هو 2032-12-31.');
        $this->assertDatabaseCount('training_programs', 0);

        $program = $this->createProgram(['start_date' => '2032-12-31', 'end_date' => '2033-01-31']);
        $this->putJson(self::API.'/'.$program->id, $outside + ['expected_revision' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertSame('2032-12-31', $program->fresh()->start_date->toDateString());
        $this->assertSame(1, $program->fresh()->revision);
    }

    public function test_legacy_future_draft_can_be_corrected_but_cannot_be_published_beyond_the_horizon(): void
    {
        $this->login();
        $draft = TrainingProgram::factory()->create(array_replace(self::FIELDS, [
            'start_date' => '2050-01-01', 'end_date' => '2050-01-31', 'drafted_at' => now(),
        ]));
        $url = self::API.'/'.$draft->id;

        $this->putJson($url, ['name' => 'Planning draft', 'expected_revision' => 1])->assertOk();
        $this->postJson($url.'/restore', ['expected_revision' => 2])->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertTrue($draft->fresh()->isDraft());
        $this->putJson($url, ['start_date' => '2032-12-31', 'end_date' => '2033-01-31', 'expected_revision' => 2])->assertOk();
        $this->postJson($url.'/restore', ['expected_revision' => 3])->assertOk()->assertJsonPath('data.is_draft', false);
    }

    public function test_audited_writes_check_revision_and_allow_deletion_one_second_before_opening(): void
    {
        $actor = $this->login();
        $program = $this->createProgram();
        $url = self::API.'/'.$program->id;
        $this->putJson($url, ['name' => 'Renamed', 'expected_revision' => 1])->assertOk()->assertJsonPath('data.revision', 2);
        $this->putJson($url, ['name' => 'Stale', 'expected_revision' => 1])->assertConflict();
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('expected_revision');
        $this->postJson($url.'/archive')->assertUnprocessable()->assertJsonValidationErrors('expected_revision');
        $this->postJson($url.'/archive', ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'stale');
        $this->deleteJson($url, ['expected_revision' => 1])->assertConflict();
        $this->travelTo(Carbon::parse('2030-01-09 23:59:59'));
        $this->deleteJson($url, ['expected_revision' => 2])->assertOk();
        $this->deleteJson($url, ['expected_revision' => 2])->assertNotFound();
        $this->assertDatabaseMissing('training_programs', ['id' => $program->id]);
        $audit = DB::table('training_program_audits')->orderBy('id')->get();
        $this->assertSame(['create', 'update', 'delete'], $audit->pluck('action')->all());
        $this->assertSame([$actor->id], $audit->pluck('actor_id')->unique()->values()->all());
        $this->assertSame('Winter Training', json_decode($audit[1]->before_values, true)['name']);
        $this->assertSame('Renamed', json_decode($audit[2]->before_values, true)['name']);
    }

    public static function phases(): array
    {
        return [
            ['2030-01-09', 'upcoming'], ['2030-01-10', 'registration_open'], ['2030-01-20 23:59:59', 'registration_open'],
            ['2030-01-21', 'registration_closed'], ['2030-02-01', 'in_progress'], ['2030-02-28', 'in_progress'], ['2030-03-01', 'completed'],
        ];
    }

    #[DataProvider('phases')]
    public function test_hr_can_edit_dates_before_completion_and_postponing_registration_never_unlocks_deletion(string $at, string $phase): void
    {
        $this->login();
        $program = $this->createProgram();
        $url = self::API.'/'.$program->id;
        $this->travelTo(Carbon::parse($at));
        $this->getJson($url)->assertJsonPath('data.phase', $phase);
        $this->getJson($url.'/checkProgramStatus')->assertJsonPath('data', $phase === 'registration_open' ? 'Open' : 'Closed');
        if ($phase === 'completed') {
            $this->putJson($url, ['end_date' => '2031-03-31'])
                ->assertConflict()->assertJsonPath('code', 'PROGRAM_COMPLETED');
            $this->deleteJson($url, ['expected_revision' => 1])
                ->assertConflict()->assertJsonPath('code', 'PROGRAM_COMPLETED');
            $this->assertSame('2030-02-28', $program->fresh()->end_date->toDateString());

            return;
        }
        if ($phase !== 'upcoming') {
            $this->deleteJson($url, ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'opened');
        }
        $this->putJson($url, [
            'application_start_date' => '2031-01-01', 'application_end_date' => '2031-01-31',
            'start_date' => '2031-02-01', 'end_date' => '2031-03-31',
            'registration_has_opened' => false,
        ])->assertOk()->assertJsonPath('data.phase', 'upcoming');
        if ($phase === 'upcoming') {
            $this->deleteJson($url, ['expected_revision' => 2])->assertOk();
        } else {
            $this->deleteJson($url, ['expected_revision' => 2])->assertConflict()->assertJsonPath('data.reason', 'opened');
        }
    }

    public function test_applicants_require_confirmation_for_date_changes_and_other_linked_records_block_deletion(): void
    {
        $this->login();
        $program = $this->createProgram();
        $url = self::API.'/'.$program->id;
        Application::factory()->forProgram($program)->create();
        $this->getJson(self::API.'/management/list')->assertJsonPath('data.programs.0.has_applicants', true);
        $this->deleteJson($url, ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'linked');
        $this->putJson($url, ['name' => 'Renamed'])->assertOk();
        $dates = ['end_date' => '2030-03-01'];
        $this->putJson($url, $dates)->assertConflict()->assertJsonPath('data.reason', 'confirm_dates');
        $this->assertSame('2030-02-28', $program->fresh()->end_date->toDateString());
        $this->putJson($url, $dates + ['confirm_date_change' => true])->assertOk()->assertJsonPath('data.end_date', '2030-03-01');

        $second = $this->createProgram([
            'application_start_date' => '2031-01-01', 'application_end_date' => '2031-01-31',
            'start_date' => '2031-02-01', 'end_date' => '2031-03-31',
        ]);
        Program::factory()->create(['training_program_id' => $second->id, 'department_id' => Department::factory()->create()->id]);
        $this->deleteJson(self::API.'/'.$second->id, ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'linked');
    }

    public function test_legacy_unknown_history_cannot_be_overwritten_and_deleted(): void
    {
        $this->login();
        $program = $this->createProgram();
        DB::table('training_programs')->where('id', $program->id)->update(['registration_has_opened' => null]);
        $url = self::API.'/'.$program->id;
        $this->putJson($url, ['name' => 'Updated', 'registration_has_opened' => false])->assertOk();
        $this->deleteJson($url, ['expected_revision' => 2])->assertConflict()->assertJsonPath('data.reason', 'unknown_history');
    }

    public function test_program_selection_falls_back_to_ongoing_training_and_handles_no_eligible_cycle(): void
    {
        $hr = $this->login();
        $program = $this->createProgram();
        $this->createProgram([
            'draft' => true,
            'name' => 'Future draft',
            'application_start_date' => '2030-03-02',
            'application_end_date' => '2030-03-05',
            'start_date' => '2030-03-06',
            'end_date' => '2030-03-31',
        ]);
        $supervisor = $this->login('SUPERVISOR');
        Trainer::factory()->create([
            'user_id' => $supervisor->id,
            'department_id' => Department::factory()->create()->id,
        ]);
        $service = app(TrainingProgramService::class);

        foreach (['2030-02-28 15:00:00' => $program->id, '2030-03-01' => null] as $time => $expectedProgramId) {
            $this->travelTo(Carbon::parse($time));
            $this->assertSame($expectedProgramId, $service->upcomingTrainingProgram()?->id);

            $this->actingAs($hr, 'api');
            $this->getJson('/api/v1/application/assignedAndQualifiedApplications')->assertOk()->assertJsonPath('data', []);
            $this->getJson('/api/v1/application/interviewApplications')->assertOk()->assertJsonPath('data', []);

            $this->actingAs($supervisor, 'api');
            $this->getJson('/api/v1/application/trainer/assigned')->assertOk()->assertJsonPath('data', []);
            $this->getJson('/api/v1/application/trainer/interview')->assertOk()->assertJsonPath('data', []);
        }
    }

    public function test_hr_can_save_a_draft_and_publish_it_when_ready(): void
    {
        $this->login();
        $this->travelTo(Carbon::parse('2030-01-10'));
        $draft = $this->createProgram(['draft' => true]);
        $this->assertSame('archived', $draft->phase());
        $this->assertNull($draft->archived_at);
        $this->assertTrue($draft->isDraft());
        $this->assertFalse($draft->registration_has_opened);
        $this->getJson(self::API.'/openProgram')->assertNotFound();
        $this->getJson(self::API.'/management/list')->assertJsonPath('data.programs.0.phase', 'archived')
            ->assertJsonPath('data.programs.0.is_draft', true)
            ->assertJsonPath('data.programs.0.administratively_archived_at', null);
        $this->postJson(self::API.'/'.$draft->id.'/archive', ['expected_revision' => 1])->assertConflict()
            ->assertJsonPath('data.blockers', ['PROGRAM_NOT_COMPLETED']);
        $this->postJson(self::API.'/'.$draft->id.'/restore')->assertUnprocessable()->assertJsonValidationErrors('expected_revision');
        $this->postJson(self::API.'/'.$draft->id.'/restore', ['expected_revision' => 1])->assertOk()->assertJsonPath('data.phase', 'registration_open');
        $this->assertFalse($draft->fresh()->isDraft());
        $this->assertDatabaseHas('training_program_audits', ['training_program_id' => $draft->id, 'action' => 'publish']);
        $this->getJson(self::API.'/openProgram')->assertJsonPath('data.id', $draft->id);
        $this->deleteJson(self::API.'/'.$draft->id, ['expected_revision' => 2])->assertConflict()->assertJsonPath('data.reason', 'opened');
    }

    public function test_registration_reminders_reach_only_active_hr_once_per_program_date(): void
    {
        $hr = $this->login();
        $draft = $this->createProgram(['draft' => true]);
        $this->createProgram(['name' => 'Published Training', 'application_start_date' => '2030-03-10', 'application_end_date' => '2030-03-20', 'start_date' => '2030-04-01', 'end_date' => '2030-04-28']);
        $this->login('SUPERVISOR');
        $inactiveHr = $this->login();
        $inactiveHr->update(['status' => 'inactive']);

        $this->travelTo(Carbon::parse('2030-01-06'));
        $this->artisan('training-programs:remind-hr')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);

        $this->travelTo(Carbon::parse('2030-01-07'));
        $this->artisan('training-programs:remind-hr')->assertSuccessful();
        $this->artisan('training-programs:remind-hr')->assertSuccessful();
        $notice = Notification::where('type', 'training_program_registration_reminder')->sole();
        $this->assertNull($notice->notifier_id);
        $this->assertSame($draft->id, $notice->metadata['training_program_id']);
        $this->assertStringContainsString('publish', $notice->description);
        $this->assertSame([$hr->id], $notice->notified()->pluck('notified_id')->all());
        Mail::assertNothingSent();

        $this->actingAs($hr, 'api');
        $this->putJson(self::API.'/'.$draft->id, ['application_start_date' => '2030-01-11'])->assertOk();
        $this->travelTo(Carbon::parse('2030-01-07 12:00:00'));
        $this->artisan('training-programs:remind-hr')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 1);

        $this->travelTo(Carbon::parse('2030-01-08'));
        $this->artisan('training-programs:remind-hr')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 2);

        $this->travelTo(Carbon::parse('2030-03-07'));
        $this->artisan('training-programs:remind-hr')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 2);
        Mail::assertNothingSent();
    }

    public function test_archive_preserves_records_and_restores_only_to_completed(): void
    {
        $actor = $this->login();
        $program = $this->createProgram();
        $url = self::API.'/'.$program->id;
        $trainee = $this->enrollTrainee($program);
        $plan = Program::factory()->create(['training_program_id' => $program->id, 'department_id' => $trainee->department_id]);
        $milestone = Milestone::factory()->create(['program_id' => $plan->id]);
        $task = Task::factory()->create(['milestone_id' => $milestone->id, 'trainee_id' => $trainee->id]);
        $leave = VacationRequest::factory()->create(['trainee_id' => $trainee->id, 'status' => VacationRequestStatus::ACCEPTED]);

        $this->advanceToArchiveReview();
        $this->getJson($url.'/archive-readiness')->assertOk()->assertJsonPath('data.blockers', ['PROGRAM_NOT_COMPLETED']);
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->getJson($url.'/archive-readiness')->assertOk()->assertJsonPath('data.can_archive', true)
            ->assertJsonPath('data.warnings', ['EVALUATIONS_INCOMPLETE', 'CERTIFICATES_UNISSUED']);
        $this->postJson($url.'/archive', ['expected_revision' => 1])->assertOk()
            ->assertJsonPath('data.phase', 'archived')->assertJsonPath('data.delete_block', 'archived');
        $this->getJson($url.'/archive-readiness')->assertOk()->assertJsonPath('data.blockers', ['PROGRAM_ARCHIVED']);
        $this->getJson(self::API.'/openProgram')->assertNotFound();
        $this->getJson($url)->assertNotFound();
        $this->getJson(self::API.'/management/list')->assertJsonPath('data.programs.0.phase', 'archived');
        $this->deleteJson($url, ['expected_revision' => 2])->assertConflict();
        $this->postJson($url.'/restore', ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'stale');
        $this->putJson($url, ['end_date' => '2030-03-01', 'confirm_date_change' => true])->assertConflict();
        $this->postJson($url.'/restore', ['expected_revision' => 2])->assertOk()->assertJsonPath('data.phase', 'completed')
            ->assertJsonPath('data.completion_at', '2030-03-01T00:00:00+03:00');
        $this->getJson(self::API.'/openProgram')->assertNotFound();
        $this->assertSame(TraineeStatus::COMPLETED, $trainee->fresh()->status);
        $this->assertSame(UserStatus::INACTIVE, $trainee->user->status);
        $this->assertSame(TaskStatus::PENDING, $task->fresh()->status);
        $this->assertSame(VacationRequestStatus::ACCEPTED, $leave->fresh()->status);
        $this->assertSame('2030-02-28', $program->fresh()->end_date->toDateString());
        $this->postJson($url.'/archive', ['expected_revision' => 3])->assertOk()->assertJsonPath('data.revision', 4);
        $audits = DB::table('training_program_audits')->where('training_program_id', $program->id)
            ->whereIn('action', ['archive', 'restore'])->orderBy('id')->get();
        $this->assertSame(['archive', 'restore', 'archive'], $audits->pluck('action')->all());
        $this->assertEquals([$actor->id], $audits->pluck('actor_id')->unique()->values()->all());
        $this->assertNotNull($audits[1]->created_at);
    }

    public function test_legacy_early_archive_remains_read_only_even_after_its_original_cutoff(): void
    {
        $this->login();
        $program = $this->createProgram();
        $url = self::API.'/'.$program->id;
        $this->postJson($url.'/archive', ['expected_revision' => 1], ['Accept-Language' => 'ar'])->assertConflict()
            ->assertJsonPath('message', __('training_program.archive_blocked', locale: 'ar'))
            ->assertJsonPath('data.blockers', ['PROGRAM_NOT_COMPLETED']);
        $program->forceFill(['archived_at' => now()])->save();
        $archivedAt = $program->archived_at;
        $this->travelTo(Carbon::parse('2030-01-12'));
        Storage::fake('private');
        $file = fn () => \Tests\Support\PdfUpload::make('document.pdf');
        $application = [
            'training_program_id' => $program->id,
            'full_name' => 'Test Applicant',
            'email' => 'applicant@example.net',
            'phone_number' => '0945123456',
            'birth_date' => '2000-01-01',
            'city' => 'damascus',
            'year_of_study' => 'graduated',
            'gpa' => 90,
            'commitment' => true,
            'previous_training' => false,
            'how_heard' => 'social media',
            'home_address' => 'Damascus',
            'university' => 'Damascus University',
            'field_of_study' => 'IT & Software Engineering',
            'academic_major' => 'IT',
            'technical_skills' => 'Programming',
            'national_id_number' => '12345678901',
            'cv' => $file(), 'national_id' => $file(), 'academic_qualification' => $file(), 'personal_photo' => $file(),
        ];
        $this->withHeader('X-Application-Session', \App\Services\Training\GuestApplicationSession::issue());
        $this->postJson('/api/v1/application', $application)->assertConflict();
        $this->assertDatabaseCount('applications', 0);
        $this->putJson($url, ['end_date' => '2030-03-01'])->assertConflict()->assertJsonPath('code', 'PROGRAM_ARCHIVED');
        $this->deleteJson($url, ['expected_revision' => 1])->assertConflict();
        $this->postJson($url.'/restore', ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'legacy_archive');
        $this->advanceToArchiveReview();
        $this->artisan('training-programs:update-status')->assertSuccessful();
        (new CompleteTraineesJob($program))->handle();
        $this->postJson($url.'/restore', ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'legacy_archive');
        $this->assertEquals($archivedAt, $program->fresh()->archived_at);
        $this->assertNull($program->fresh()->completed_on);
        $this->assertDatabaseMissing('training_program_audits', ['action' => 'restore']);
    }

    public function test_archive_rechecks_all_pending_operations_after_a_readiness_check(): void
    {
        $actor = $this->login();
        $program = $this->createProgram();
        $url = self::API.'/'.$program->id;
        $trainee = $this->enrollTrainee($program);
        $evaluation = Evaluation::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id, 'score' => 90]);

        $this->advanceToArchiveReview();
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->getJson($url.'/archive-readiness')->assertOk()->assertJsonPath('data.can_archive', true);

        $request = ReevaluationRequest::factory()->create([
            'trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id, 'evaluation_id' => $evaluation->id,
            'status' => EvaluationRequestStatus::PENDING, 'decision_note' => null,
        ]);
        $certificate = Certificate::factory()->create([
            'trainee_id' => $trainee->id, 'training_program_id' => $program->id, 'state' => CertificateState::Queued,
        ]);
        $survey = Survey::create([
            'training_program_id' => $program->id, 'created_by' => $actor->id, 'title' => 'Feedback',
            'status' => SurveyStatus::SCHEDULED, 'include_completed_trainees' => true,
        ]);
        $this->postJson($url.'/archive', ['expected_revision' => 1])->assertConflict()
            ->assertJsonPath('data.blockers', ['REEVALUATION_PENDING', 'CERTIFICATE_ISSUANCE_PENDING', 'SURVEY_ACTIVE'])
            ->assertJsonPath('data.revision', 1);
        $this->assertNull($program->fresh()->archived_at);
        $this->assertSame(EvaluationRequestStatus::PENDING, $request->fresh()->status);

        $this->artisan('evaluations:expire-requests')->assertSuccessful();
        $certificate->forceFill(['state' => CertificateState::Generating])->save();
        $survey->update(['status' => SurveyStatus::OPEN]);
        $this->getJson($url.'/archive-readiness')->assertOk()
            ->assertJsonPath('data.blockers', ['CERTIFICATE_ISSUANCE_PENDING', 'SURVEY_ACTIVE'])
            ->assertJsonPath('data.warnings', ['CERTIFICATES_UNISSUED']);

        $certificate->forceFill(['state' => CertificateState::Failed])->save();
        $survey->update(['status' => SurveyStatus::CLOSED]);
        $this->getJson($url.'/archive-readiness')->assertOk()->assertJsonPath('data.can_archive', true)
            ->assertJsonPath('data.warnings', ['CERTIFICATES_UNISSUED']);
        $this->postJson($url.'/archive', ['expected_revision' => 1])->assertOk();
        $this->postJson($url.'/restore', ['expected_revision' => 2])->assertOk();
        $this->assertSame(EvaluationRequestStatus::EXPIRED, $request->fresh()->status);
        $this->assertSame('90.00', $evaluation->fresh()->score);
        $this->assertSame(SurveyStatus::CLOSED, $survey->fresh()->status);
    }

    private function enrollTrainee(TrainingProgram $program): Trainee
    {
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->create(['user_id' => User::factory()->create()->id, 'department_id' => $department->id]);
        $application = Application::factory()->forProgram($program)->create(['status' => 'active']);

        return Trainee::factory()->create([
            'application_id' => $application->id, 'user_id' => User::factory()->create()->id,
            'department_id' => $department->id, 'trainer_id' => $trainer->id,
        ]);
    }

    public function test_date_changes_notify_only_affected_people_once_with_the_committed_dates(): void
    {
        $this->login();
        $program = $this->createProgram();
        $department = Department::factory()->create();
        $supervisor = User::factory()->create();
        $trainer = Trainer::factory()->create(['user_id' => $supervisor->id, 'department_id' => $department->id]);
        $applicant = Application::factory()->forProgram($program)->create(['status' => 'qualified']);
        $applicant->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        $active = Application::factory()->forProgram($program)->create(['status' => 'active']);
        $trainee = Trainee::factory()->create([
            'application_id' => $active->id, 'user_id' => User::factory()->create()->id,
            'department_id' => $department->id, 'trainer_id' => $trainer->id,
        ]);
        Application::factory()->forProgram($program)->create(['status' => 'rejected']);
        $url = self::API.'/'.$program->id;
        $this->putJson($url, ['name' => 'Spring'])->assertOk();
        $change = ['end_date' => '2030-03-10'];
        $this->putJson($url, $change)->assertConflict();
        Mail::assertNothingQueued();
        $this->assertDatabaseCount('notifications', 0);
        $this->putJson($url, $change + ['confirm_date_change' => true])->assertOk();
        $this->putJson($url, $change)->assertOk();
        Mail::assertQueued(ProgramDatesChangedMail::class, fn ($mail) => $mail->hasTo($applicant->email)
            && $mail->schedule['end_date'] === '2030-03-10' && str_contains($mail->render(), 'Spring'));
        Mail::assertQueuedCount(1);
        $notice = Notification::where('type', 'training_program.dates_changed')->sole();
        $this->assertSame($program->id, $notice->metadata['training_program_id']);
        $this->assertEqualsCanonicalizing([$trainee->user_id, $supervisor->id], $notice->notified()->pluck('notified_id')->all());
        $this->assertDatabaseCount('notification_deliveries', 2);
    }

    public function test_a_certificate_alone_protects_a_program_and_a_trainee_protects_their_application_cycle(): void
    {
        $this->login();
        $program = $this->createProgram();
        $other = TrainingProgram::factory()->create();
        $application = Application::factory()->forProgram($other)->create();
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->create(['user_id' => User::factory()->create()->id, 'department_id' => $department->id]);
        $trainee = Trainee::factory()->create([
            'application_id' => $application->id, 'user_id' => User::factory()->create()->id,
            'department_id' => $department->id, 'trainer_id' => $trainer->id,
        ]);
        Certificate::factory()->create(['trainee_id' => $trainee->id, 'training_program_id' => $program->id]);
        $this->deleteJson(self::API.'/'.$program->id, ['expected_revision' => 1])->assertConflict()->assertJsonPath('data.reason', 'linked');
        $this->deleteJson(self::API.'/'.$other->id, ['expected_revision' => 1])->assertConflict();
        $this->assertDatabaseHas('trainees', ['id' => $trainee->id]);
        $this->assertDatabaseHas('certificates', ['training_program_id' => $program->id]);
    }

    public function test_scheduler_and_old_jobs_use_current_dates_and_keep_the_last_registration_day_open(): void
    {
        $this->login();
        $program = $this->createProgram();
        $this->travelTo(Carbon::parse('2030-01-15'));
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->assertTrue($program->fresh()->registration_has_opened);
        $this->travelTo(Carbon::parse('2030-01-20 23:59:59'));
        (new CloseTrainingApplicationsJob($program))->handle(app(TrainingProgramService::class));
        $this->assertSame('Open', $program->fresh()->status->value);
        $this->travelTo(Carbon::parse('2030-01-21'));
        (new OpenTrainingApplicationsJob($program))->handle(app(TrainingProgramService::class));
        $this->assertSame('Closed', $program->fresh()->status->value);
    }
}

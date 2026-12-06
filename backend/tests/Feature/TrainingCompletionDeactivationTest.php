<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserStatus;
use App\Enums\VacationRequestStatus;
use App\Jobs\CompleteTraineesJob;
use App\Jobs\SendAccountCreatedEmailJob;
use App\Models\Absence;
use App\Models\Application;
use App\Models\Certificate;
use App\Models\Department;
use App\Models\Evaluation;
use App\Models\Evidence;
use App\Models\Milestone;
use App\Models\Program;
use App\Models\Task;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Models\VacationRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\CertificateFixtures;
use Tests\Support\UsesIsolatedForwardMigrations;
use Tests\TestCase;

final class TrainingCompletionDeactivationTest extends TestCase
{
    use CertificateFixtures, UsesIsolatedForwardMigrations;

    private const SESSION = '/api/v1/notification/unread-count';

    private const LOGIN = '/api/v1/auth/login';

    private const ENDED = 'Your training program has ended, and your account is no longer active.';

    private const ENDED_AR = 'انتهى برنامجك التدريبي، ولم يعد حسابك نشطاً.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => str_repeat('completion-test-', 8)]);
        $this->at('2030-07-13 12:00:00');
    }

    public function test_expired_accounts_are_denied_at_damascus_midnight_even_before_any_job_runs(): void
    {
        $program = $this->cycle();
        $trainee = $this->enrolled($program);
        $user = $trainee->user;
        $this->login($user)->assertOk();

        $this->at('2030-07-14 23:58:00');
        $desktop = $this->login($user, 'Desktop browser')->assertOk()->json('data.token');
        $resetToken = Password::createToken($user);
        $this->at('2030-07-14 23:59:59');
        $mobile = $this->login($user, 'Mobile browser')->assertOk()->json('data.token');
        $this->assertNotSame($desktop, $mobile);
        $this->bearer($desktop)->getJson(self::SESSION)->assertOk();
        $this->bearer($mobile)->getJson(self::SESSION)->assertOk();
        (new CompleteTraineesJob($program))->handle();
        $this->assertSame(UserStatus::ACTIVE, $user->fresh()->status);

        $this->at('2030-07-15 00:00:00');
        // The persisted account is still active, and both JWTs are only minutes old.
        $this->assertSame(UserStatus::ACTIVE, $user->fresh()->status);
        foreach ([$desktop, $mobile] as $token) {
            $this->bearer($token)->getJson(self::SESSION, ['Accept-Language' => 'en'])->assertUnauthorized()
                ->assertJsonPath('data.reason', 'training_program_ended');
            $this->bearer($token)->postJson('/api/v1/auth/changePassword', [
                'current_password' => '12345678', 'new_password' => 'not-allowed-2026',
                'new_password_confirmation' => 'not-allowed-2026',
            ])->assertUnauthorized();
        }
        $this->login($user)->assertUnauthorized()->assertJsonPath('message', self::ENDED)->assertJsonMissingPath('data.token');
        $this->login($user, locale: 'ar')->assertUnauthorized()->assertJsonPath('message', self::ENDED_AR);
        $this->assertRecoveryDenied($user, $resetToken);
        $this->assertSame(0, $user->fresh()->session_version);
    }

    public function test_job_deactivates_only_due_trainee_accounts_and_revokes_credentials_once(): void
    {
        $program = $this->cycle();
        $finished = $this->enrolled($program);
        $ongoing = $this->enrolled($this->cycle('2030-07-20'));
        $dismissed = $this->enrolled($program);
        $hr = $this->member('HR');
        $supervisor = $finished->trainer->user;
        $this->actingAs($hr, 'api')->postJson("/api/v1/trainee/fire/{$dismissed->id}", ['reason' => 'Historical dismissal'])->assertOk();

        // Staff privileges must remain available even if a legacy record links the account to a trainee.
        $this->enrolled($program, account: $hr);
        $this->enrolled($program, account: $supervisor);
        $this->at('2030-07-14 23:57:00');
        $user = $finished->user;
        $version = $user->fresh()->session_version;
        $desktop = $this->login($user, 'Desktop browser')->assertOk()->json('data.token');
        $this->travel(1)->seconds();
        $mobile = $this->login($user, 'Mobile browser')->assertOk()->json('data.token');
        $resetToken = Password::createToken($user);
        foreach (['desktop-push' => $desktop, 'mobile-push' => $mobile] as $deviceToken => $jwt) {
            $this->bearer($jwt)->postJson('/api/v1/notification/device-tokens', ['token' => $deviceToken])->assertOk();
        }
        $ongoing->user->deviceTokens()->create(['token' => 'ongoing-push', 'platform' => 'web']);
        $ongoingResetToken = Password::createToken($ongoing->user);

        $this->at('2030-07-15 00:00:00');
        $job = new CompleteTraineesJob($program);
        $job->handle();
        $job->handle();
        $this->assertCompleted($finished);
        $this->assertSame($version + 1, $user->fresh()->session_version);
        $this->assertSame(0, $user->deviceTokens()->count());
        $this->assertFalse(Password::tokenExists($user, $resetToken));
        foreach ([$desktop, $mobile] as $token) {
            $this->bearer($token)->getJson(self::SESSION)->assertUnauthorized();
        }
        $this->login($user)->assertUnauthorized()->assertJsonPath('message', self::ENDED);
        $this->assertRecoveryDenied($user, $resetToken);
        foreach ([$ongoing->user, $hr, $supervisor] as $unaffected) {
            $this->assertSame(UserStatus::ACTIVE, $unaffected->fresh()->status);
            $this->assertSame(0, $unaffected->fresh()->session_version);
            $token = $this->login($unaffected)->assertOk()->json('data.token');
            $this->bearer($token)->getJson(self::SESSION)->assertOk();
        }
        $this->assertSame(TraineeStatus::ACTIVE, $ongoing->fresh()->status);
        $this->assertSame(ApplicationStatus::ACTIVE, $ongoing->application->fresh()->status);
        $this->assertSame(1, $ongoing->user->deviceTokens()->count());
        $this->assertTrue(Password::tokenExists($ongoing->user, $ongoingResetToken));
        $this->assertSame(TraineeStatus::FIRED, $dismissed->fresh()->status);
        $this->assertSame(ApplicationStatus::FIRED, $dismissed->application->fresh()->status);
        $this->assertSame(UserStatus::FIRED, $dismissed->user->fresh()->status);
        $this->assertSame(1, $dismissed->user->fresh()->session_version);
        $this->assertSame('Historical dismissal', $dismissed->fire()->firstOrFail()->reason);
    }

    public function test_stale_job_respects_extensions_and_later_edits_do_not_reactivate_completed_accounts(): void
    {
        $program = $this->cycle();
        $trainee = $this->enrolled($program);
        $job = new CompleteTraineesJob($program);
        $program->fresh()->update(['end_date' => '2030-07-19']);
        $this->at('2030-07-15 00:00:00');
        $job->handle();
        $this->assertSame(UserStatus::ACTIVE, $trainee->user->fresh()->status);
        $this->assertSame(0, $trainee->user->fresh()->session_version);
        $this->login($trainee->user)->assertOk();

        $this->at('2030-07-20 00:00:00');
        $job->handle();
        $this->assertCompleted($trainee);
        $program->fresh()->update(['end_date' => '2030-07-31']);
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->assertCompleted($trainee);
        $this->assertSame(1, $trainee->user->fresh()->session_version);
        $this->login($trainee->user)->assertUnauthorized()->assertJsonPath('message', self::ENDED);
    }

    public function test_scheduler_recovers_missed_jobs_and_repairs_legacy_completed_accounts(): void
    {
        $program = $this->cycle();
        $missed = $this->enrolled($program);
        $legacy = $this->enrolled($program);
        $legacy->application->update(['status' => ApplicationStatus::COMPLETED]);
        $legacy->update(['status' => TraineeStatus::COMPLETED]);
        $legacyAccepted = $this->enrolled($program);
        $legacyAccepted->application->update(['status' => ApplicationStatus::ACCEPTED]);
        $unactivated = Application::factory()->forProgram($program)->accepted()->create();
        $this->at('2030-07-16 12:00:00');
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->artisan('training-programs:update-status')->assertSuccessful();
        foreach ([$missed, $legacy, $legacyAccepted] as $trainee) {
            $this->assertCompleted($trainee);
            $this->assertSame(1, $trainee->user->fresh()->session_version);
        }
        $this->assertSame(ApplicationStatus::ACCEPTED, $unactivated->fresh()->status);
    }

    public function test_extension_is_denied_after_cutoff_even_before_completion_runs(): void
    {
        Queue::fake();
        $program = $this->cycle();
        $trainee = $this->enrolled($program);
        $this->at('2030-07-14 23:59:30');
        $jwt = $this->login($trainee->user)->assertOk()->json('data.token');
        $this->at('2030-07-15 00:01:00');
        $this->assertSame(UserStatus::ACTIVE, $trainee->user->fresh()->status);
        $this->bearer($jwt)->getJson(self::SESSION)->assertUnauthorized();

        Auth::forgetGuards();
        $this->flushHeaders()->actingAs($this->member('HR'), 'api');
        $this->putJson("/api/v1/training_program/{$program->id}", [
            'end_date' => '2030-07-22', 'confirm_date_change' => true,
        ])->assertConflict()->assertJsonPath('code', 'PROGRAM_COMPLETED');
        $this->assertSame('2030-07-14', $program->fresh()->end_date->toDateString());
        $this->assertSame(UserStatus::ACTIVE, $trainee->user->fresh()->status);
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->assertCompleted($trainee);
        $this->assertSame(1, $trainee->user->fresh()->session_version);
        $this->bearer($jwt)->getJson(self::SESSION)->assertUnauthorized();
    }

    public function test_completion_failure_rolls_back_application_trainee_and_auth_changes_before_reconciliation(): void
    {
        $program = $this->cycle();
        $trainee = $this->enrolled($program);
        $alsoDue = $this->enrolled($this->cycle('2030-07-13'));
        $user = $trainee->user;
        $this->at('2030-07-14 23:59:00');
        $resetToken = Password::createToken($user);
        $user->deviceTokens()->create(['token' => 'rollback-push', 'platform' => 'web']);
        $this->at('2030-07-15 00:00:00');
        $fail = true;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$fail, $user) {
            if ($fail && preg_match('/^delete from ["`]?device_tokens/i', $query) && (int) $bindings[0] === $user->id) {
                throw new RuntimeException('Simulated Firebase registration cleanup failure');
            }
        });
        try {
            (new CompleteTraineesJob($program))->handle();
            $this->fail('The simulated failure did not abort completion.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated Firebase registration cleanup failure', $exception->getMessage());
        }
        $this->assertSame(ApplicationStatus::ACTIVE, $trainee->application->fresh()->status);
        $this->assertSame(TraineeStatus::ACTIVE, $trainee->fresh()->status);
        $this->assertSame(UserStatus::ACTIVE, $user->fresh()->status);
        $this->assertSame(0, $user->fresh()->session_version);
        $this->assertSame(1, $user->deviceTokens()->count());
        $this->assertTrue(Password::tokenExists($user, $resetToken));
        $this->login($user)->assertUnauthorized();

        $this->artisan('training-programs:update-status')->assertFailed();
        $this->assertCompleted($alsoDue);
        $this->assertSame(UserStatus::ACTIVE, $user->fresh()->status);
        $fail = false;
        $this->artisan('training-programs:update-status')->assertSuccessful();
        $this->assertCompleted($trainee);
        $this->assertSame(1, $user->fresh()->session_version);
        $this->assertSame(0, $user->deviceTokens()->count());
        $this->assertFalse(Password::tokenExists($user, $resetToken));
    }

    public function test_late_activation_does_not_create_an_account_or_send_an_onboarding_email(): void
    {
        Queue::fake();
        $this->member('TRAINEE'); // Activation uses the existing role record.
        $program = $this->cycle();
        $trainer = $this->trainerForCycle();
        $application = Application::factory()->forProgram($program)->accepted()->create();
        $application->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        $hr = $this->member('HR');
        $this->at('2030-07-15 00:00:00');
        $this->actingAs($hr, 'api')->getJson("/api/v1/application/activateTrainee/{$application->id}")
            ->assertConflict()->assertJsonPath('code', 'PROGRAM_COMPLETED');
        $this->assertSame(ApplicationStatus::ACCEPTED, $application->fresh()->status);
        $this->assertNull($application->trainee()->first());
        $this->assertDatabaseMissing('users', ['email' => $application->email]);
        Queue::assertNotPushed(SendAccountCreatedEmailJob::class);
    }

    public function test_hr_can_access_history_and_issue_certificates_after_training_completion(): void
    {
        Storage::fake('local');
        Storage::fake('private');
        $program = $this->cycle();
        $trainee = $this->enrolled($program);
        $archivedGraduate = $this->enrolled($program);
        $hr = $this->member('HR');
        $version = $this->version($hr, []);
        $certificate = Certificate::factory()->create(['trainee_id' => $archivedGraduate->id, 'training_program_id' => $program->id]);
        Storage::disk('local')->put($certificate->path, '%PDF synthetic historical certificate');
        $this->at('2030-07-14 23:59:00');
        $jwt = $this->login($archivedGraduate->user)->assertOk()->json('data.token');
        $module = Program::factory()->create(['training_program_id' => $program->id, 'trainer_id' => $trainee->trainer_id, 'department_id' => $trainee->department_id]);
        $milestone = Milestone::factory()->create(['program_id' => $module->id]);
        $task = Task::factory()->completed()->create(['trainee_id' => $trainee->id, 'milestone_id' => $milestone->id]);
        $evidence = Evidence::factory()->create(['task_id' => $task->id]);
        $evaluation = Evaluation::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id]);
        $absence = Absence::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id, 'date' => '2030-07-10']);
        $leave = VacationRequest::factory()->create(['trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id,
            'start_date' => '2030-07-11', 'end_date' => '2030-07-11', 'status' => VacationRequestStatus::ACCEPTED,
        ]);

        $this->at('2030-07-15 00:00:00');
        (new CompleteTraineesJob($program))->handle();
        $this->assertCompleted($trainee);
        $this->assertCompleted($archivedGraduate);
        foreach ([$trainee, $trainee->application, $task, $evidence, $evaluation, $absence, $leave, $certificate] as $record) {
            $this->assertModelExists($record);
        }
        $this->assertSame(VacationRequestStatus::ACCEPTED, $leave->fresh()->status);
        $this->bearer($jwt)->getJson("/api/v1/certificates/{$certificate->id}/download")->assertUnauthorized();
        Auth::forgetGuards();
        $this->flushHeaders()->actingAs($hr, 'api');
        $this->getJson('/api/v1/trainee?status=completed')->assertOk()->assertJsonFragment(['id' => $trainee->id]);
        $this->getJson("/api/v1/attendance/trainees/{$trainee->id}")->assertOk()
            ->assertJsonPath('data.id', $trainee->id)->assertJsonPath('data.total_absences', 1);
        $this->getJson('/api/v1/evaluation/allEvaluations')->assertOk()->assertJsonPath('data.0.id', $evaluation->id);
        $this->getJson("/api/v1/certificates/archive/programs/{$program->id}/certificates")->assertOk()
            ->assertJsonFragment(['id' => $certificate->id]);
        $this->getJson("/api/v1/certificates/{$certificate->id}/download?format=json")->assertOk()
            ->assertJsonPath('content', base64_encode('%PDF synthetic historical certificate'));
        $path = "/api/v1/certificates/issuance/programs/{$program->id}";
        $this->getJson($path.'/roster')->assertOk()->assertJsonPath('data.counts.ready', 1);
        $this->postJson($path.'/confirm', ['template_version_id' => $version->id, 'trainee_ids' => [$trainee->id],
            'request_key' => (string) Str::uuid(), 'confirmed' => true,
        ])->assertAccepted()->assertJsonPath('data.total', 1);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Damascus'));
    }

    private function cycle(string $end = '2030-07-14'): TrainingProgram
    {
        return TrainingProgram::factory()->create([
            'application_start_date' => '2030-06-01', 'application_end_date' => '2030-06-10',
            'start_date' => '2030-07-01', 'end_date' => $end,
        ]);
    }

    private function trainerForCycle(): Trainer
    {
        $department = Department::firstOrCreate(['name' => 'Network Engineering', 'location' => 'damascus']);

        return Trainer::factory()->create(['user_id' => $this->member('SUPERVISOR')->id, 'department_id' => $department->id]);
    }

    private function enrolled(TrainingProgram $program, ?User $account = null): Trainee
    {
        $trainer = $this->trainerForCycle();
        $application = Application::factory()->forProgram($program)->create([
            'status' => ApplicationStatus::ACTIVE, 'full_name' => 'Completed Trainee',
        ]);

        return Trainee::factory()->create(['user_id' => ($account ?? $this->member('TRAINEE'))->id,
            'trainer_id' => $trainer->id, 'department_id' => $trainer->department_id, 'application_id' => $application->id,
        ]);
    }

    private function login(User $user, string $device = 'TMS test browser', string $locale = 'en')
    {
        Auth::forgetGuards();

        return $this->flushHeaders()->postJson(self::LOGIN, ['email' => $user->email, 'password' => '12345678'], [
            'User-Agent' => $device, 'Accept-Language' => $locale,
        ]);
    }

    private function bearer(string $token): static
    {
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();

        return $this->withToken($token);
    }

    private function assertCompleted(Trainee $trainee): void
    {
        $this->assertSame(ApplicationStatus::COMPLETED, $trainee->application->fresh()->status);
        $this->assertSame(TraineeStatus::COMPLETED, $trainee->fresh()->status);
        $this->assertSame(UserStatus::INACTIVE, $trainee->user->fresh()->status);
    }

    private function assertRecoveryDenied(User $user, string $resetToken): void
    {
        $this->flushHeaders()->postJson('/api/v1/auth/forgotPassword', ['email' => $user->email])->assertBadRequest();
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email, 'token' => $resetToken, 'password' => 'forbidden-reset-2030',
            'password_confirmation' => 'forbidden-reset-2030',
        ])->assertBadRequest();
        $this->assertSame($user->password, $user->fresh()->password);
    }
}

<?php

namespace Tests\Feature;

use App\Models\{Absence, Application, Department, Evaluation, Role, Trainee, Trainer, TrainingProgram, User};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Auth, DB, Hash, Mail, Password, Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class A3VerificationTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN = '/api/v1/auth/login';
    private const RESET = '/api/v1/auth/reset-password';
    private const POLL = '/api/v1/notification/unread-count';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => bin2hex(random_bytes(48))]);
        Carbon::setTestNow(now()->startOfHour());
    }

    private function member(string $role, array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
        return $user;
    }

    private function login(User $user, string $password = '12345678'): string
    {
        return $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => $password])
            ->assertOk()->json('data.token');
    }

    private function callWith(string $jwt, string $method, string $path, array $body = [])
    {
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();
        return $this->json($method, $path, $body, ['Authorization' => 'Bearer '.$jwt]);
    }

    public function test_history_after_role_removal_transfer_and_retirement(): void
    {
        $hr = $this->member('HR');
        $admin = $this->login($hr);
        $user = $this->member('SUPERVISOR');
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->for($department)->for($user)->create();
        $program = TrainingProgram::factory()->create(['end_date' => today()->addMonth()]);
        $app = Application::factory()->forProgram($program)->create(['status' => 'active']);
        $trainee = Trainee::factory()->for($trainer)->for($department)->for($app)
            ->for($this->member('TRAINEE'))->create();
        $evaluation = Evaluation::factory()->for($trainer)->for($trainee)->create();
        $absence = Absence::factory()->for($trainer)->for($trainee)->create();
        $jwt = $this->login($user);
        $event = DB::table('security_audit_events')->where('actor_id', $user->id)->where('action', 'login')->sole();
        $url = '/api/v1/trainee/trainer';
        $this->callWith($jwt, 'GET', $url)->assertOk();
        $user->roles()->detach();
        $this->assertSame($trainer->id, $user->fresh()->trainer->id);
        $this->callWith($jwt, 'GET', $url)->assertForbidden();
        $user->roles()->attach(Role::where('role', 'SUPERVISOR')->sole());
        $next = $this->callWith($admin, 'PUT', '/api/v1/trainer/'.$trainer->id,
            ['department_id' => Department::factory()->create()->id])->assertOk()->json('data.id');
        $this->assertNotSame($trainer->id, $next);
        $this->callWith($jwt, 'GET', $url)->assertUnauthorized();
        $this->callWith($admin, 'DELETE', '/api/v1/trainer/'.$next)->assertOk();
        foreach ([$absence, $evaluation, $trainee] as $record) {
            $original = $record->fresh()->trainer;
            $this->assertSame($trainer->id, $original->id);
            $this->assertSame($department->id, $original->department_id);
            $this->assertSame($user->id, $original->user->id);
        }
        $this->assertEquals($event, DB::table('security_audit_events')->find($event->id));
        $this->assertSame($user->email, User::findOrFail($event->actor_id)->email);
    }

    public function test_stale_and_never_used_accounts_at_the_scheduled_cutoff(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(fn ($e) => str_contains($e->command ?? '', 'accounts:disable-dormant'));
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->isDue(app()));
        $old = $this->member('HR');
        $jwt = $this->login($old);
        $old->forceFill(['last_login_at' => now()->subDays(61)])->save();
        $never = $this->member('HR', ['created_at' => now()->subDays(61)]);
        $new = $this->member('HR');
        $active = $this->member('HR', ['created_at' => now()->subDays(100), 'last_login_at' => now()->subDays(59)]);
        $this->callWith($jwt, 'GET', self::POLL)->assertUnauthorized();
        $this->postJson(self::LOGIN, ['email' => $old->email, 'password' => '12345678'])->assertUnauthorized();
        $this->artisan('accounts:disable-dormant')->expectsOutput('Accounts disabled: 2')->assertSuccessful();
        foreach ([$old, $never] as $account) {
            $this->assertNotNull($account->fresh()->dormant_at);
        }
        foreach ([$new, $active] as $account) {
            $this->callWith($this->login($account), 'GET', self::POLL)->assertOk();
        }
    }

    public function test_login_timestamp_is_persisted_independently_of_activity(): void
    {
        $user = $this->member('HR');
        $when = now();
        $jwt = $this->login($user);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->callWith($jwt, 'POST', '/api/v1/auth/activity')->assertOk();
        $this->assertTrue(Schema::hasColumn('users', 'last_login_at'), 'No users.last_login_at');
        $this->assertTrue($when->eq(Carbon::parse($user->fresh()->last_login_at)));
    }

    public function test_upgrade_recovers_only_successful_login_dates_from_utc_audit_records(): void
    {
        $user = $this->member('HR');
        $other = $this->member('HR');
        $this->login($user);
        Carbon::setTestNow(now()->addMinutes(20));
        $this->login($user);
        $latest = now();
        Carbon::setTestNow(now()->addMinutes(5));
        $this->postJson(self::LOGIN, ['email' => $other->email, 'password' => 'invalid'])->assertUnauthorized();
        $user->forceFill(['last_login_at' => null])->save();
        $migration = require database_path('migrations/2026_12_14_000002_add_login_and_password_history.php');
        $migration->backfillLogins();
        $this->assertTrue($latest->eq($user->fresh()->last_login_at));
        $this->assertNull($other->fresh()->last_login_at);
    }

    public function test_background_poll_cannot_extend_interactive_deadline(): void
    {
        $jwt = $this->login($this->member('HR'));
        Carbon::setTestNow(now()->addMinutes(config('session.lifetime'))->subSecond());
        $this->callWith($jwt, 'GET', self::POLL)->assertOk();
        Carbon::setTestNow(now()->addSeconds(2));
        $this->callWith($jwt, 'GET', self::POLL)->assertUnauthorized();
        $this->callWith($jwt, 'POST', '/api/v1/auth/activity')->assertUnauthorized();
    }

    public static function policies(): iterable
    {
        foreach (['activation', 'reset', 'change'] as $flow) {
            foreach (['short' => 'Abc1!', 'no number' => 'LongPassword!', 'no letter' => '123456789012!',
                'no mixed case' => 'lowercaseonly1!', 'no symbol' => 'UpperLower1234'] as $name => $value) {
                yield "$flow $name" => [$flow, $value];
            }
        }
    }

    private function setPassword(User $user, string $value)
    {
        return $this->postJson(self::RESET, ['email' => $user->email, 'token' => Password::createToken($user),
            'password' => $value, 'password_confirmation' => $value]);
    }

    #[DataProvider('policies')]
    public function test_new_password_rules(string $flow, string $value): void
    {
        $user = $this->member('HR', $flow === 'activation' ? ['password' => null, 'must_change_password' => true] : []);
        if ($flow === 'change') {
            $this->callWith($this->login($user), 'POST', '/api/v1/auth/changePassword', [
                'current_password' => '12345678', 'new_password' => $value, 'new_password_confirmation' => $value,
            ])->assertUnprocessable()->assertJsonValidationErrors('new_password');
        } else {
            $this->setPassword($user, $value)->assertUnprocessable()->assertJsonValidationErrors('password');
        }
        $this->assertSame($user->password, $user->fresh()->password);
    }

    public function test_reactivation_cannot_restore_password_used_before_email_change(): void
    {
        $hr = $this->login($this->member('HR'));
        $old = 'Former!Choice42';
        $user = $this->member('SUPERVISOR', ['password' => $old]);
        $trainer = Trainer::factory()->for($user)->for(Department::factory()->create())->create();
        $this->callWith($hr, 'PUT', '/api/v1/trainer/'.$trainer->id, ['email' => 'next@example.test'])->assertOk();
        $this->assertNull($user->refresh()->password);
        $html = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getHtmlBody();
        $this->assertSame(1, preg_match('/[?&]token=([a-zA-Z0-9]+)/', html_entity_decode($html), $matches));
        $this->assertTrue(Password::tokenExists($user, $matches[1]));
        $this->postJson(self::RESET, ['email' => $user->email, 'token' => $matches[1],
            'password' => $old, 'password_confirmation' => $old])->assertUnprocessable();
    }

    public function test_current_strong_password_is_rejected_on_reset_and_change(): void
    {
        $value = 'Former!Choice42';
        $user = $this->member('HR', ['password' => $value]);
        $jwt = $this->login($user, $value);
        $this->setPassword($user, $value)->assertUnprocessable();
        $this->callWith($jwt, 'POST', '/api/v1/auth/changePassword', [
            'current_password' => $value, 'new_password' => $value, 'new_password_confirmation' => $value,
        ])->assertUnprocessable();
        $this->assertSame($user->password, $user->fresh()->password);
    }

    public function test_previous_password_cannot_be_reused_on_reset(): void
    {
        $old = 'Former!Choice42';
        $user = $this->member('HR', ['password' => $old]);
        $this->setPassword($user, 'Different!Choice43')->assertOk();
        $result = $this->setPassword($user, $old);
        $this->assertSame([422, false], [$result->status(), Hash::check($old, $user->fresh()->password)]);
    }

    public function test_previous_password_cannot_be_reused_on_change(): void
    {
        $old = 'Former!Choice42';
        $user = $this->member('HR', ['password' => $old]);
        $new = 'Different!Choice43';
        $this->setPassword($user, $new)->assertOk();
        $this->callWith($this->login($user, $new), 'POST', '/api/v1/auth/changePassword', [
            'current_password' => $new, 'new_password' => $old, 'new_password_confirmation' => $old,
        ])->assertUnprocessable()->assertJsonValidationErrors('new_password');
    }

    public function test_lock_status_and_parity_across_the_fifth_failure_and_expiry(): void
    {
        $user = $this->member('HR');
        $responses = [];
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            foreach ([$user->email, 'missing@example.test'] as $email) {
                $r = $this->postJson(self::LOGIN, ['email' => $email, 'password' => $attempt === 6 ? '12345678' : 'wrong-password']);
                $r->assertStatus($attempt === 6 ? 429 : 401);
                if ($attempt === 6) {
                    $r->assertHeader('Retry-After', '900');
                }
                $responses[$attempt][] = [$r->status(), $r->getContent()];
            }
            $this->assertSame(...$responses[$attempt]);
        }
        $this->assertTrue($user->fresh()->locked_until->eq(now()->addMinutes(15)));
        Carbon::setTestNow(now()->addMinutes(15));
        $this->login($user);
        $this->assertSame(429, $responses[6][0][0]);
    }

    public function test_administrative_restore_unlocks_and_forces_a_new_password(): void
    {
        $user = $this->member('SUPERVISOR');
        $jwt = $this->login($user);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => 'bad-password'])->assertUnauthorized();
        }
        $before = $user->fresh()->session_version;
        $oldLink = Password::createToken($user);
        $exit = $this->artisan('accounts:restore', ['id' => $user->id])->run();
        $this->callWith($jwt, 'GET', self::POLL)->assertUnauthorized();
        $user->refresh();
        $this->assertSame([0, true, true, true], [$exit, $user->locked_until === null,
            $user->must_change_password, $user->session_version > $before]);
        $this->assertNull($user->password);
        $this->assertFalse(Password::tokenExists($user, $oldLink));
        $this->setPassword($user, 'Restored!Choice42')->assertOk();
        $this->assertFalse($user->fresh()->must_change_password);
        $this->callWith($this->login($user, 'Restored!Choice42'), 'GET', self::POLL)->assertOk();
        $this->callWith($jwt, 'GET', self::POLL)->assertUnauthorized();
    }

    public function test_policy_and_history_follow_configuration_without_exposing_hashes(): void
    {
        $this->getJson('/api/v1/auth/password-policy')->assertOk()->assertExactJson(['minimum' => 12]);
        config(['auth.accounts.password_min' => 16, 'auth.accounts.history' => 2]);
        $this->getJson('/api/v1/auth/password-policy')->assertOk()->assertExactJson(['minimum' => 16]);
        $first = 'Original!Password42';
        $user = $this->member('HR', ['password' => $first]);
        $this->setPassword($user, 'Shorter!Pass42')->assertUnprocessable();
        $this->setPassword($user, 'Second!Password42')->assertOk();
        $this->setPassword($user, 'Third!Password42')->assertOk();
        $this->setPassword($user, $first)->assertUnprocessable();
        $user->refresh();
        $this->assertArrayNotHasKey('password_history', $user->toArray());
        $this->assertCount(2, $user->password_history);
        $this->assertTrue(Hash::check($first, $user->password_history[1]));
        $this->assertStringNotContainsString($user->password_history[1], $user->getRawOriginal('password_history'));
        $this->setPassword($user, 'Fourth!Password42')->assertOk();
        $this->setPassword($user, $first)->assertOk();
    }

    public function test_lock_is_account_wide_and_retry_status_tracks_client_denials(): void
    {
        config(['auth.accounts.login_attempts' => 2, 'auth.accounts.window_minutes' => 3,
            'auth.accounts.lock_minutes' => 4]);
        $user = $this->member('HR');
        $wrong = ['email' => $user->email, 'password' => 'bad-password'];
        $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        Carbon::setTestNow(now()->addMinutes(3));
        $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        $this->assertNull($user->fresh()->locked_until);
        $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        $this->postJson(self::LOGIN, $wrong)->assertStatus(429)->assertHeader('Retry-After', '240');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.5']);
        $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => '12345678'])->assertUnauthorized();
        Carbon::setTestNow(now()->addMinutes(4));
        $this->login($user);
    }

    public function test_survey_only_token_is_confined_to_survey_routes_and_logout(): void
    {
        $hr = $this->login($this->member('HR'));
        $alumnus = $this->member('TRAINEE');
        $program = TrainingProgram::factory()->create(['application_start_date' => today()->subMonth(),
            'application_end_date' => today()->subWeek(), 'start_date' => today()->subDay(), 'end_date' => today()->addWeek()]);
        $application = Application::factory()->forProgram($program)->create(['status' => 'active']);
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->for($department)->for($this->member('SUPERVISOR'))->create();
        Trainee::factory()->for($alumnus)->for($trainer)->for($department)->for($application)->create(['status' => 'completed']);
        $id = $this->callWith($hr, 'POST', '/api/v1/hr/surveys', [
            'training_program_id' => $program->id, 'title' => 'Exit survey', 'include_completed_trainees' => true,
            'questions' => [['prompt' => 'What helped?', 'type' => 'text', 'required' => true]],
        ])->assertCreated()->json('data');
        $this->callWith($hr, 'POST', '/api/v1/hr/surveys/'.$id['id'].'/publish',
            ['expected_revision' => $id['revision'], 'start_mode' => 'now'])->assertOk();
        $jwt = $this->login($alumnus);
        $this->callWith($jwt, 'GET', '/api/v1/trainee/surveys/'.$id['id'])->assertOk();
        $this->assertTrue(Auth::guard('api')->payload()->get('survey_only'));
        $this->callWith($jwt, 'GET', self::POLL)->assertUnauthorized()->assertJsonPath('data.reason', 'training_program_ended');
        $activity = $this->callWith($jwt, 'POST', '/api/v1/auth/activity');
        $this->callWith($jwt, 'GET', '/api/v1/auth/logout')->assertOk();
        $this->callWith($jwt, 'GET', '/api/v1/trainee/surveys/'.$id['id'])->assertUnauthorized();
        $activity->assertUnauthorized()->assertJsonPath('data.reason', 'training_program_ended');
    }
}

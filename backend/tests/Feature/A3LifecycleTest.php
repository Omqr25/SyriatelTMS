<?php

namespace Tests\Feature;

use App\Models\{Application, Department, Role, Trainer, TrainingProgram, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB, Hash, Password, Storage};
use Tests\TestCase;

final class A3LifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN = '/api/v1/auth/login';
    private const RESET = '/api/v1/auth/reset-password';
    private const POLL = '/api/v1/notification/unread-count';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => bin2hex(random_bytes(48))]);
        $this->freezeSecond();
    }

    private function member(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
        return $user;
    }

    private function login(User $user): string
    {
        return $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => '12345678'])
            ->assertOk()->json('data.token');
    }

    private function bearer(string $token, string $method, string $url, array $data = [])
    {
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();
        return $this->json($method, $url, $data, ['Authorization' => 'Bearer '.$token]);
    }

    public function test_transfer_keeps_history_but_revokes_old_access_and_delete_retires_identity(): void
    {
        Storage::fake('private');
        $hr = $this->login($this->member('HR'));
        $user = $this->member('SUPERVISOR');
        $trainer = Trainer::factory()->forUser($user)->forDepartment(Department::factory()->create())->create();
        $cycle = TrainingProgram::factory()->create(['start_date' => today()->subDay(), 'end_date' => today()->addMonth()]);
        $application = Application::factory()->forProgram($cycle)->create(['status' => 'assigned', 'cv' => 'private/one.pdf']);
        $assignment = $application->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        Storage::disk('private')->put($application->cv, 'sample');
        $cv = "/api/v1/application/{$application->id}/attachments/cv";
        $token = $this->login($user);
        $this->bearer($token, 'GET', $cv)->assertOk();
        $reset = Password::createToken($user);
        $user->deviceTokens()->create(['token' => 'test-device', 'platform' => 'web']);
        $url = '/api/v1/trainer/'.$trainer->id;
        $move = ['department_id' => Department::factory()->create()->id];
        $this->bearer($token, 'PUT', $url, $move)->assertForbidden();
        $newId = $this->bearer($hr, 'PUT', $url, $move)->assertOk()->json('data.id');
        $this->assertNotSame($trainer->id, $newId);
        $this->assertSame($trainer->department_id, $trainer->fresh()->department_id);
        $this->assertSame($trainer->id, $assignment->fresh()->trainer_id);
        $this->assertSame($newId, $user->fresh()->trainer->id);
        $this->assertSame('pending', $application->fresh()->status->value);
        $this->assertDatabaseHas('security_audit_events', ['action' => 'screening_released', 'resource_id' => $application->id]);
        $this->assertSame(0, $user->deviceTokens()->count());
        $this->assertFalse(Password::tokenExists($user, $reset));
        $this->bearer($token, 'GET', $cv)->assertUnauthorized();
        $fresh = $this->login($user);
        $this->bearer($fresh, 'GET', $cv)->assertForbidden();
        $this->bearer($hr, 'PUT', $url, $move)->assertNotFound();
        $this->bearer($hr, 'GET', "/api/v1/application/{$application->id}/assign/{$trainer->id}")->assertNotFound();
        $url = '/api/v1/trainer/'.$newId;
        $this->bearer($hr, 'PUT', $url, $move)->assertOk();
        $this->bearer($fresh, 'GET', self::POLL)->assertOk();
        $this->bearer($hr, 'DELETE', $url)->assertOk();
        $this->bearer($fresh, 'GET', self::POLL)->assertUnauthorized();
        $this->bearer($hr, 'DELETE', $url)->assertNotFound();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'status' => 'inactive', 'password' => null]);
        $this->assertSame($trainer->id, $assignment->fresh()->trainer_id);
        $this->assertDatabaseMissing('user_roles', ['user_id' => $user->id]);
        $this->assertDatabaseCount('supervisor_identity_history', 2);
        $this->artisan('accounts:restore', ['id' => $user->id])->assertFailed();
    }

    public function test_email_change_requires_new_activation_and_retains_encrypted_identity(): void
    {
        $hr = $this->login($this->member('HR'));
        $user = $this->member('SUPERVISOR');
        $trainer = Trainer::factory()->forUser($user)->forDepartment(Department::factory()->create())->create();
        $token = $this->login($user);
        Password::createToken($user);
        $url = '/api/v1/trainer/'.$trainer->id;
        $this->bearer($hr, 'PUT', $url, ['email' => 'new@example.test'])->assertOk();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'new@example.test']);
        $this->assertNull($user->fresh()->password);
        $this->bearer($token, 'GET', self::POLL)->assertUnauthorized();
        $history = DB::table('supervisor_identity_history')->sole();
        $this->assertStringNotContainsString($user->email, $history->encrypted_identity);
        $this->assertSame($user->email, decrypt($history->encrypted_identity)['email']);
        $user->roles()->attach(Role::where('role', 'HR')->sole());
        $this->bearer($hr, 'DELETE', $url)->assertForbidden();
    }

    public function test_failure_window_lock_and_auto_unlock_preserve_response_parity(): void
    {
        $user = $this->member('HR');
        $jwt = $this->login($user);
        $wrong = ['email' => $user->email, 'password' => 'invalid-password'];
        $valid = ['password' => '12345678'] + $wrong;
        $baseline = $this->postJson(self::LOGIN, ['email' => 'absent@example.test'] + $wrong)->assertUnauthorized()->json();
        $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        $this->travel(15)->minutes();
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson(self::LOGIN, $wrong)->assertUnauthorized()->assertExactJson($baseline);
            $this->assertCount($i, $user->fresh()->login_failures);
        }
        $this->assertDatabaseHas('security_audit_events', ['action' => 'account_locked', 'resource_id' => $user->id]);
        $this->bearer($jwt, 'GET', self::POLL)->assertUnauthorized();
        $this->travel(14)->minutes();
        $this->postJson(self::LOGIN, $valid)->assertStatus(429)->assertHeader('Retry-After', '60');
        $this->travel(1)->minute();
        $this->postJson(self::LOGIN, $valid)->assertOk();
        $this->assertNull($user->fresh()->login_failures);
        $this->bearer($jwt, 'GET', self::POLL)->assertUnauthorized();
    }

    public function test_dormancy_is_enabled_and_only_an_explicit_restore_allows_recovery(): void
    {
        $user = $this->member('HR');
        $jwt = $this->login($user);
        $reset = Password::createToken($user);
        $user->forceFill(['last_login_at' => now()->subDays(60)])->save();
        $this->assertTrue(config('auth.accounts.disable_dormant'));
        config(['auth.accounts.disable_dormant' => false]);
        $this->artisan('accounts:disable-dormant')->assertSuccessful();
        $this->bearer($jwt, 'GET', self::POLL)->assertOk();
        $this->assertTrue($user->fresh()->last_login_at->eq(now()->subDays(60)));
        config(['auth.accounts.disable_dormant' => true]);
        $this->bearer($jwt, 'GET', self::POLL)->assertUnauthorized();
        $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => '12345678'])->assertUnauthorized();
        $this->artisan('accounts:disable-dormant')->assertSuccessful();
        $this->artisan('accounts:disable-dormant')->expectsOutput('Accounts disabled: 0')->assertSuccessful();
        $this->assertFalse(Password::tokenExists($user, $reset));
        $this->postJson('/api/v1/auth/forgotPassword', ['email' => $user->email])->assertOk();
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->artisan('accounts:restore', ['id' => $user->id])->assertSuccessful();
        $this->assertNull($user->fresh()->password);
        $this->bearer($jwt, 'GET', self::POLL)->assertUnauthorized();
        $this->postJson('/api/v1/auth/forgotPassword', ['email' => $user->email])->assertOk();
        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    public function test_recent_failures_survive_the_first_attempt_aging_out(): void
    {
        $user = $this->member('HR');
        $wrong = ['email' => $user->email, 'password' => 'invalid-password'];
        $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        $this->travel(14)->minutes();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        }
        $this->travel(2)->minutes();
        $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        $this->assertNull($user->fresh()->locked_until);
        $this->postJson(self::LOGIN, $wrong)->assertUnauthorized();
        $this->assertTrue($user->fresh()->locked_until->isFuture());
    }

    public function test_foreground_activity_does_not_replace_login_for_dormancy(): void
    {
        $user = $this->member('HR');
        $token = $this->login($user);
        $user->forceFill(['last_login_at' => now()->subDays(59)])->save();
        $this->bearer($token, 'POST', '/api/v1/auth/activity')->assertOk();
        $this->assertTrue($user->fresh()->last_activity_at->eq(now()));
        $this->travel(1)->day();
        $this->artisan('accounts:disable-dormant')->expectsOutput('Accounts disabled: 1')->assertSuccessful();
        $this->assertNotNull($user->fresh()->dormant_at);
    }

    public function test_change_and_recovery_enforce_complexity_and_reuse_without_consuming_link(): void
    {
        $user = $this->member('HR');
        $jwt = $this->login($user);
        $user->update(['password' => 'existing-secret1']);
        $body = ['email' => $user->email, 'token' => Password::createToken($user)];
        foreach (['short123', 'only-letters', '123456789012', str_repeat('أ', 36).'1', 'existing-secret1'] as $value) {
            $this->postJson(self::RESET, $body + ['password' => $value, 'password_confirmation' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('password');
            $this->bearer($jwt, 'POST', '/api/v1/auth/changePassword', ['current_password' => 'existing-secret1',
                'new_password' => $value, 'new_password_confirmation' => $value])
                ->assertUnprocessable()->assertJsonValidationErrors('new_password');
            $this->assertTrue(Password::tokenExists($user, $body['token']));
        }
        $this->postJson(self::RESET, $body + ['password' => 'New-password1', 'password_confirmation' => 'New-password1'])->assertOk();
        $this->assertTrue(Hash::check('New-password1', $user->fresh()->password));
    }
}

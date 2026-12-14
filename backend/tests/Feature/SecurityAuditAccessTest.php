<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class SecurityAuditAccessTest extends TestCase
{
    use RefreshDatabase;

    private bool $offline = false;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => bin2hex(random_bytes(48)), 'app.frontend_url' => 'http://localhost']);
        $this->user = User::factory()->create();
        $this->user->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        DB::connection()->beforeExecuting(function (string $sql) {
            if ($this->offline && str_starts_with($sql, 'insert into') && str_contains($sql, 'security_audit_events')) {
                throw new RuntimeException('private-diagnostic');
            }
        });
    }

    public static function logoutRoles(): array
    {
        return [
            'current role' => [['SUPERVISOR'], 'SUPERVISOR'],
            'removed' => [[], null],
            'ambiguous' => [['HR', 'TRAINEE'], null],
            'lookup failed' => [['HR'], null, true],
        ];
    }

    #[DataProvider('logoutRoles')]
    public function test_logout_uses_current_sole_role_and_revokes_even_if_lookup_fails(
        array $roles, ?string $expected, bool $failLookup = false,
    ): void {
        $this->user->load('roles');
        $token = Auth::guard('api')->login($this->user);
        $this->user->roles()->sync(array_map(fn ($role) => Role::firstOrCreate(['role' => $role])->id, $roles));
        $attempted = false;
        DB::connection()->beforeExecuting(function ($sql) use ($failLookup, &$attempted) {
            if ($failLookup && str_contains($sql, 'user_roles')) {
                $attempted = true;
                throw new RuntimeException('private-lookup');
            }
        });

        $this->withToken($token)->getJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame($failLookup, $attempted);
        $this->assertDatabaseCount('security_audit_events', 1);
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'logout', 'actor_id' => $this->user->id, 'actor_role' => $expected,
        ]);
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/hr/profile')->assertUnauthorized();
    }

    public function test_login_and_logout_handle_storage_failures_without_leaks(): void
    {
        $login = '/api/v1/auth/login';
        $body = ['email' => $this->user->email, 'password' => '12345678'];
        $this->postJson($login, ['email' => 'unknown@example.test'] + $body)->assertUnauthorized();
        $this->assertDatabaseHas('security_audit_events', ['action' => 'login', 'outcome' => 'failure', 'actor_id' => null]);
        $token = $this->postJson($login, $body)->assertOk()->json('data.token');
        $this->assertDatabaseHas('security_audit_events', ['action' => 'login', 'actor_id' => $this->user->id, 'actor_role' => 'HR']);
        $this->assertDatabaseCount('security_audit_events', 2);
        $this->assertStringNotContainsString($this->user->email, DB::table('security_audit_events')->get()->toJson());

        Log::spy();
        $this->offline = true;
        $failure = $this->postJson($login, $body, ['Accept-Language' => 'ar'])->assertStatus(503)
            ->assertExactJson(['message' => __('messages.error.server_error', [], 'ar')]);
        Log::shouldHaveReceived('error')->once()->with('Security audit unavailable.', [
            'action' => 'login', 'request_id' => $failure->headers->get('X-Request-ID'),
        ]);
        $this->postJson($login, ['password' => 'incorrect'] + $body)->assertUnauthorized();
        $this->withToken($token)->getJson('/api/v1/auth/logout')->assertOk();
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/hr/profile')->assertUnauthorized();
    }

    public function test_only_actual_denials_are_recorded_once_and_remain_denied_on_failure(): void
    {
        $this->getJson('/api/v1/unknown')->assertNotFound();
        $this->getJson('/api/v1/hr/profile')->assertUnauthorized();
        $this->actingAs($this->user, 'api')->getJson('/api/v1/hr/profile')->assertOk();
        $this->getJson('/api/v1/supervisor/profile')->assertForbidden();
        $this->user->must_change_password = true;
        $this->getJson('/api/v1/hr/profile')->assertForbidden();
        $this->assertDatabaseCount('security_audit_events', 3);
        $this->assertSame(2, DB::table('security_audit_events')->where('action', 'authorize')
            ->where('actor_id', $this->user->id)->where('outcome', 'denied')->count());
        $this->offline = true;
        $this->getJson('/api/v1/hr/profile')->assertForbidden()->assertJsonPath('data.reason', 'password_change_required');
    }

    public function test_credential_mutations_and_broker_consumption_roll_back_together(): void
    {
        $user = $this->user->refresh();
        $hash = $user->password;
        $token = Password::createToken($user);
        $user->deviceTokens()->create(['token' => 'synthetic-device', 'platform' => 'web']);
        $this->offline = true;
        $this->actingAs($user, 'api')->postJson('/api/v1/auth/changePassword', [
            'current_password' => '12345678', 'new_password' => 'next-password2', 'new_password_confirmation' => 'next-password2',
        ])->assertStatus(503);
        $this->assertSame($hash, $user->refresh()->password);
        $this->assertTrue(Password::tokenExists($user, $token));
        $reset = ['token' => $token, 'email' => $user->email, 'password' => 'chosen-password2', 'password_confirmation' => 'chosen-password2'];
        $user->update(['password' => null, 'must_change_password' => true]);
        $this->postJson('/api/v1/auth/reset-password', $reset)->assertStatus(503);
        $this->assertNull($user->refresh()->password);
        $this->assertNull($user->consumed_activation_digest);
        $this->assertSame(0, $user->session_version);
        $this->assertTrue($user->deviceTokens()->exists());
        $this->assertTrue(Password::tokenExists($user, $token));

        $this->offline = false;
        $this->postJson('/api/v1/auth/reset-password', $reset)->assertOk();
        $this->assertDatabaseHas('security_audit_events', ['action' => 'account_activation', 'actor_id' => $user->id]);
        $this->assertFalse(Password::tokenExists($user, $token));
        $this->assertFalse($user->deviceTokens()->exists());
    }

    public function test_recovery_acknowledgment_is_uniform_and_issuance_requires_a_correlated_event(): void
    {
        Notification::fake();
        $path = '/api/v1/auth/forgotPassword';
        config(['queue.default' => 'database']);
        $work = fn () => app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 2));
        $this->offline = true;
        $known = ['email' => $this->user->email];
        $unknown = $this->postJson($path, ['email' => 'unknown@example.test'])->assertOk()->json();
        $work();
        $response = $this->postJson($path, $known)->assertOk()->assertExactJson($unknown);
        $this->assertStringNotContainsString($this->user->email, DB::table('jobs')->value('payload'));
        $work();
        Notification::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('security_audit_events', 0);
        $this->assertDatabaseCount('jobs', 1);
        $this->offline = false;
        $work();
        $this->postJson($path, $known)->assertOk()->assertExactJson($unknown);
        $work();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('security_audit_events', 1);
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'password_recovery', 'actor_type' => 'system', 'resource_id' => $this->user->id,
            'request_id' => $response->headers->get('X-Request-ID'),
        ]);
        Notification::assertCount(1);
    }
}

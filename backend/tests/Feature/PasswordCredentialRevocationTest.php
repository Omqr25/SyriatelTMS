<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AuthService;
use Closure;
use App\Services\Training\ApplicantExport\ExportCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class PasswordCredentialRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const CHANGE = '/api/v1/auth/changePassword';

    private const RESET = '/api/v1/auth/reset-password';

    private const LOGIN = '/api/v1/auth/login';

    private const ACCOUNT = '/api/v1/hr/profile';

    private const PUSH = '/api/v1/notification/device-tokens';

    private const INITIAL_PASSWORD = 'original-test-password';

    private const NEW_PASSWORD = ' Updated-test-password2 ';

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => str_repeat('session-test-', 8)]);
    }

    public function test_password_change_revokes_every_previous_device_token_and_password_reset_link(): void
    {
        $user = $this->user();
        $otherUser = $this->user();
        $otherToken = $this->login($otherUser, 'Other account browser');
        $otherResetToken = Password::createToken($otherUser);
        $otherUser->deviceTokens()->create(['token' => 'other-account-device', 'platform' => 'web']);
        $tokens = $this->loginOnTwoDevices($user);
        $resetToken = Password::createToken($user);

        $download = $this->signedDownload($user, $tokens[1]);
        $this->get($download)->assertNotFound(); // Authentication succeeds before the artifact lookup.

        $this->bearer($tokens[0])->postJson(self::CHANGE, $this->changeBody())->assertOk();
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'password_change', 'outcome' => 'success', 'actor_id' => $user->id,
        ]);

        $this->assertSame(1, $user->fresh()->session_version);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertFalse(Password::tokenExists($user, $resetToken));
        $this->assertSame(0, $user->deviceTokens()->count());

        $this->assertTokensRevoked($tokens);
        $this->get($download)->assertUnauthorized();
        $this->postJson(self::RESET, $this->resetBody($user, $resetToken))->assertUnprocessable();

        $this->bearer($otherToken)->getJson(self::ACCOUNT)->assertOk();
        $this->assertTrue(Password::tokenExists($otherUser, $otherResetToken));
        $this->assertSame(1, $otherUser->deviceTokens()->count());
        $this->assertOnlyNewPasswordCanAuthenticate($user);
    }

    public function test_validation_and_cleanup_failures_preserve_all_credentials(): void
    {
        $user = $this->user();
        $tokens = $this->loginOnTwoDevices($user);
        $resetToken = Password::createToken($user);
        $originalHash = $user->password;
        $user->forceFill(['must_change_password' => true])->save();

        $this->bearer($tokens[0])->postJson(self::CHANGE, [
            'current_password' => 'incorrect-current-password',
        ] + $this->changeBody())->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertTrue($user->fresh()->must_change_password);

        $cleanupAttempted = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$cleanupAttempted): void {
            if (preg_match('/^delete from ["`]?password_reset_tokens/i', $query)) {
                $cleanupAttempted = true;
                throw new RuntimeException('Simulated failure while removing password reset tokens.');
            }
        });
        $this->bearer($tokens[0])->postJson(self::CHANGE, $this->changeBody())->assertServerError();
        $this->assertTrue($cleanupAttempted);

        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertSame(0, $user->fresh()->session_version);
        $this->assertTrue($user->fresh()->must_change_password);
        $this->assertTrue(Password::tokenExists($user, $resetToken));
        $this->assertSame(2, $user->deviceTokens()->count());
        foreach ($tokens as $token) {
            $this->bearer($token)->getJson(self::ACCOUNT)->assertForbidden()
                ->assertJsonPath('data.reason', 'password_change_required');
        }
    }

    public function test_mandatory_password_change_blocks_protected_routes_but_allows_change_and_logout(): void
    {
        $user = $this->user();
        $user->forceFill(['must_change_password' => true])->save();
        $desktop = $this->login($user, 'Desktop browser');
        $mobile = $this->login($user, 'Mobile browser');
        $signedOut = $this->login($user, 'Another browser');
        $this->assertTrue(Auth::guard('api')->setToken($desktop)->payload()->get('must_change_password'));

        $this->bearer($desktop)->getJson(self::ACCOUNT)->assertForbidden()
            ->assertJsonPath('data.reason', 'password_change_required');
        $this->bearer($mobile)->postJson(self::PUSH, ['token' => 'push-before-change'])->assertForbidden()
            ->assertJsonPath('data.reason', 'password_change_required');
        $this->get($this->signedDownload($user, $desktop))->assertForbidden();

        $this->bearer($signedOut)->getJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'logout', 'outcome' => 'success', 'actor_id' => $user->id,
        ]);
        $this->bearer($signedOut)->postJson(self::CHANGE, $this->changeBody())->assertUnauthorized();
        $this->bearer($desktop)->postJson(self::CHANGE, $this->changeBody())->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertSame(1, $user->fresh()->session_version);
        $this->assertTokensRevoked([$desktop, $mobile]);
        $fresh = $this->login($user, 'Restarted browser', self::NEW_PASSWORD);
        $this->assertFalse(Auth::guard('api')->setToken($fresh)->payload()->get('must_change_password'));
        $this->bearer($fresh)->getJson(self::ACCOUNT)->assertOk();
    }

    public function test_hr_provisions_supervisors_with_a_mandatory_password_change(): void
    {
        Queue::fake();
        Role::firstOrCreate(['role' => 'SUPERVISOR']);
        $hr = $this->user();
        $department = Department::factory()->create();

        $this->bearer($this->login($hr, 'HR browser'))->postJson('/api/v1/trainer', [
            'name' => 'New supervisor',
            'email' => 'new-supervisor@example.test',
            'phone_number' => '0912345678',
            'department_id' => $department->id,
        ])->assertOk();

        $newSupervisor = User::where('email', 'new-supervisor@example.test')->firstOrFail();
        $this->assertTrue($newSupervisor->must_change_password);
    }

    public function test_a_device_registration_admitted_before_password_change_cannot_restore_a_push_token(): void
    {
        $user = $this->user();
        $token = $this->login($user, 'Desktop browser');
        $user->deviceTokens()->create(['token' => 'previous-push-token', 'platform' => 'web']);

        $this->app->instance('test.change-password-before-device-registration', new class($this->changeBody())
        {
            public function __construct(private array $change) {}

            public function handle(Request $request, Closure $next): Response
            {
                app(AuthService::class)->changePassword($this->change);

                return $next($request);
            }
        });
        // Run the real password change after authentication, before the device registration controller.
        Route::getRoutes()->match(Request::create(self::PUSH, 'POST'))
            ->middleware('test.change-password-before-device-registration');

        $this->bearer($token)->postJson(self::PUSH, ['token' => 'previous-push-token'])->assertUnauthorized();
        $this->assertSame(1, $user->fresh()->session_version);
        $this->assertSame(0, $user->deviceTokens()->count());
    }

    public function test_password_reset_consumes_its_token_and_revokes_previously_issued_sessions(): void
    {
        $user = $this->user();
        $tokens = $this->loginOnTwoDevices($user);
        $resetToken = Password::createToken($user);
        $originalHash = $user->password;
        $user->forceFill(['must_change_password' => true])->save();

        $this->flushHeaders()->postJson(self::RESET, $this->resetBody($user, 'invalid-reset-token'))->assertUnprocessable();
        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertSame(0, $user->fresh()->session_version);
        $this->assertTrue($user->fresh()->must_change_password);
        $this->assertTrue(Password::tokenExists($user, $resetToken));
        $this->assertSame(2, $user->deviceTokens()->count());

        $this->postJson(self::RESET, $this->resetBody($user, $resetToken))->assertOk();
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'password_reset', 'outcome' => 'success', 'actor_id' => $user->id,
        ]);

        $this->assertSame(1, $user->fresh()->session_version);
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertSame(0, $user->deviceTokens()->count());
        $this->assertFalse(Password::tokenExists($user, $resetToken));
        $this->postJson(self::RESET, $this->resetBody($user, $resetToken))->assertUnprocessable();
        $this->assertTokensRevoked($tokens);
        $this->assertOnlyNewPasswordCanAuthenticate($user);
    }

    private function user(): User
    {
        $user = User::factory()->create(['password' => self::INITIAL_PASSWORD]);
        $user->roles()->attach(Role::firstOrCreate(['role' => 'HR']));

        return $user;
    }

    private function login(User $user, string $device, string $password = self::INITIAL_PASSWORD): string
    {
        return $this->flushHeaders()->postJson(self::LOGIN, [
            'email' => $user->email,
            'password' => $password,
        ], ['User-Agent' => $device])->assertOk()->json('data.token');
    }

    private function loginOnTwoDevices(User $user): array
    {
        $desktop = $this->login($user, 'Desktop browser');
        $this->travel(1)->seconds();
        $mobile = $this->login($user, 'Mobile browser');
        $this->assertNotSame($desktop, $mobile);

        foreach (['desktop-push-token' => $desktop, 'mobile-push-token' => $mobile] as $pushToken => $token) {
            $this->bearer($token)->getJson(self::ACCOUNT)->assertOk();
            $this->bearer($token)->postJson(self::PUSH, ['token' => $pushToken, 'platform' => 'web'])->assertOk();
        }

        return [$desktop, $mobile];
    }

    private function bearer(string $token): static
    {
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();

        return $this->withToken($token);
    }

    private function signedDownload(User $user, string $token): string
    {
        $snapshot = (string) Str::ulid();
        Auth::guard('api')->setToken($token);
        $cookie = ExportCredential::issue('download', $snapshot, 1, now()->addMinutes(10)->timestamp);
        $this->withUnencryptedCookie('tms_export', $cookie);

        return URL::temporarySignedRoute('applicant-exports.download', now()->addMinutes(10), [
            'snapshot' => $snapshot,
            'grant' => hash('sha256', $cookie),
            'artifact' => 1,
            'user' => $user->id,
        ], absolute: false);
    }

    private function changeBody(): array
    {
        return [
            'current_password' => self::INITIAL_PASSWORD,
            'new_password' => self::NEW_PASSWORD,
            'new_password_confirmation' => self::NEW_PASSWORD,
        ];
    }

    private function resetBody(User $user, string $token): array
    {
        return [
            'email' => $user->email,
            'token' => $token,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ];
    }

    private function assertTokensRevoked(array $tokens): void
    {
        foreach ($tokens as $token) {
            $this->bearer($token)->getJson(self::ACCOUNT)->assertUnauthorized();
            $this->bearer($token)->postJson(self::CHANGE, $this->changeBody())->assertUnauthorized();
            $this->bearer($token)->postJson(self::PUSH, ['token' => 'stale-device'])->assertUnauthorized();
        }
    }

    private function assertOnlyNewPasswordCanAuthenticate(User $user): void
    {
        $this->flushHeaders()->postJson(self::LOGIN, [
            'email' => $user->email,
            'password' => self::INITIAL_PASSWORD,
        ])->assertUnauthorized();
        $this->postJson(self::LOGIN, [
            'email' => $user->email,
            'password' => trim(self::NEW_PASSWORD),
        ])->assertUnauthorized();

        $token = $this->login($user, 'Restarted browser', self::NEW_PASSWORD);
        $this->bearer($token)->getJson(self::ACCOUNT)->assertOk();
    }
}

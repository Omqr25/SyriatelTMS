<?php

namespace Tests\Feature;

use App\Mail\AccountCreatedMail;
use App\Models\{Application, Department, Role, Trainer, TrainingProgram, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Auth, DB, Hash, Mail, Notification, Password};
use Tests\TestCase;

final class A2VerificationTest extends TestCase
{
    use RefreshDatabase;

    private const RESET = '/api/v1/auth/reset-password';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => bin2hex(random_bytes(48)), 'app.frontend_url' => 'https://portal.example.test']);
    }

    private function login(User $user, string $password = '12345678'): string
    {
        return $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => $password,
        ])->assertOk()->json('data.token');
    }

    private function getAs(string $token, string $path)
    {
        Auth::guard('api')->unsetToken();
        Auth::forgetGuards();
        return $this->getJson($path, ['Authorization' => 'Bearer '.$token]);
    }

    private function activate(): array
    {
        Mail::fake();
        Notification::fake();
        Role::firstOrCreate(['role' => 'TRAINEE']);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $trainer = Trainer::factory()->forUser(User::factory()->create())
            ->forDepartment(Department::factory()->create())->create();
        $cycle = TrainingProgram::factory()->create([
            'application_start_date' => today()->subDays(7), 'application_end_date' => today()->subDay(),
            'start_date' => today()->addDay(), 'end_date' => today()->addMonth(), 'status' => 'Closed',
        ]);
        $application = Application::factory()->forProgram($cycle)->create(['status' => 'accepted']);
        $application->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        $url = '/api/v1/application/activateTrainee/'.$application->id;
        $this->getJson($url)->assertUnauthorized();
        $jwt = $this->login($hr);
        $hr->roles()->detach();
        $this->getAs($jwt, $url)->assertForbidden();
        Mail::assertNothingSent();
        $hr->roles()->attach(Role::where('role', 'HR')->sole());
        $response = $this->getAs($jwt, $url)->assertOk()->getContent();
        $this->getAs($jwt, $url)->assertStatus(400);
        $user = $application->trainee()->sole()->user;
        $this->assertTrue($user->must_change_password);
        Mail::assertSentCount(1);
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        $mail = Mail::sent(AccountCreatedMail::class)->sole();
        $this->assertTrue($mail->hasTo($user->email));
        $html = $mail->render();
        $this->assertStringContainsString(e($mail->activationUrl), $html);
        $this->assertStringStartsWith('https://portal.example.test/reset-password?', $mail->activationUrl);
        parse_str(parse_url($mail->activationUrl, PHP_URL_QUERY), $params);
        $this->assertSame($user->email, $params['email']);
        $this->assertSame('1', $params['activate']);
        $token = $params['token'];
        $stored = DB::table('password_reset_tokens')->where('email', $user->email)->sole()->token;
        $this->assertNotSame($token, $stored);
        $this->assertTrue(Hash::check($token, $stored));
        $this->assertStringNotContainsString($token, $response);
        $this->assertDoesNotMatchRegularExpression('/"[^"]*password[^"]*"\s*:\s*"/i', $response);
        $this->assertDoesNotMatchRegularExpression('/password\s*[:=]/i', strip_tags($html));
        $this->assertNull($user->password);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'password' => null]);
        $password = 'chosen-activation-password2';
        return [$user, ['email' => $user->email, 'token' => $token,
            'password' => $password, 'password_confirmation' => $password]];
    }

    public function test_trainee_activation_is_bound_to_the_recipient_and_consumed(): void
    {
        [$user, $body] = $this->activate();
        $other = User::factory()->create();
        $this->postJson(self::RESET, ['email' => $other->email] + $body)->assertUnprocessable();
        $this->assertSame($other->password, $other->fresh()->password);
        $this->assertTrue(Password::tokenExists($user, $body['token']));
        $this->postJson(self::RESET, $body)->assertOk()->assertDontSee($body['password']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check($body['password'], $user->fresh()->password));
        $this->login($user, $body['password']);
    }

    public function test_activation_replay_meets_requested_http_contract(): void
    {
        [$user, $body] = $this->activate();
        $this->postJson(self::RESET, $body)->assertOk();
        $hash = $user->fresh()->password;
        $retry = $this->postJson(self::RESET, $body);
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertSame(1, $user->fresh()->session_version);
        $retry->assertStatus(410);
        $this->assertSame(hash('sha256', $body['token']), $user->fresh()->consumed_activation_digest);
        $this->assertArrayNotHasKey('consumed_activation_digest', $user->fresh()->toArray());
    }

    public function test_expired_trainee_link_leaves_password_unchanged(): void
    {
        [$user, $body] = $this->activate();
        $this->travel(config('auth.passwords.users.expire') + 1)->minutes();
        $this->postJson(self::RESET, $body)->assertUnprocessable();
        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertTrue($user->fresh()->must_change_password);
    }

    public function test_login_and_recovery_match_byte_for_byte_in_both_languages(): void
    {
        $active = User::factory()->create();
        $inactive = User::factory()->create(['status' => 'inactive']);
        $fired = User::factory()->create(['status' => 'fired']);
        foreach (['ar', 'en'] as $language) {
            $this->withHeader('Accept-Language', $language);
            foreach (['login' => 401, 'forgotPassword' => 200] as $action => $status) {
                $baseline = null;
                foreach (['missing@example.test', $inactive->email, $fired->email, $active->email, $active->email] as $email) {
                    $body = compact('email');
                    if ($action === 'login') {
                        $body['password'] = $email === $inactive->email ? '12345678' : 'wrong-password';
                    }
                    $response = $this->postJson('/api/v1/auth/'.$action, $body)->assertStatus($status);
                    $this->assertNotEmpty($response->json('message'));
                    $baseline ??= $response->getContent();
                    $this->assertSame($baseline, $response->getContent());
                }
            }
        }
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_public_auth_budgets_are_independent_and_return_retry_after(): void
    {
        foreach (['login' => 30, 'forgotPassword' => 12, 'reset-password' => 15] as $path => $limit) {
            $url = '/api/v1/auth/'.$path;
            for ($i = 0; $i < $limit; $i++) {
                $this->postJson($url, [])->assertUnprocessable();
            }
            $this->postJson($url, [])->assertStatus(429)->assertHeader('Retry-After');
        }
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/login', [])->assertUnprocessable();
    }

    public function test_activity_extends_only_its_own_live_session(): void
    {
        $url = '/api/v1/auth/activity';
        $this->postJson($url)->assertUnauthorized();
        $user = User::factory()->create();
        $active = $this->login($user);
        $idle = $this->login($user);
        $this->travel(config('session.lifetime') - 1)->minutes();
        $this->postJson($url, [], ['Authorization' => 'Bearer '.$active])->assertOk();
        $this->travel(2)->minutes();
        $this->getAs($active, '/api/v1/notification/unread-count')->assertOk();
        $this->getAs($idle, '/api/v1/notification/unread-count')->assertUnauthorized();
        $this->postJson($url, [], ['Authorization' => 'Bearer '.$idle])->assertUnauthorized();
        $this->travel(config('session.lifetime'))->minutes();
        $this->getAs($active, '/api/v1/notification/unread-count')->assertUnauthorized();
    }

    public function test_idle_and_background_polling_at_the_session_lifetime(): void
    {
        // Probe the configured session lifetime. The API uses a separate JWT guard.
        $idle = $this->login(User::factory()->create());
        $polling = $this->login(User::factory()->create());
        $url = '/api/v1/notification/unread-count';
        $lifetime = config('session.lifetime');
        for ($elapsed = 0; $elapsed < $lifetime; $elapsed += 5) {
            $this->getAs($polling, $url)->assertOk();
            $this->travel(min(5, $lifetime - $elapsed))->minutes();
        }
        $this->travel(1)->seconds();
        $this->assertSame([401, 401], [
            $this->getAs($idle, $url)->status(),
            $this->getAs($polling, $url)->status(),
        ], "After $lifetime minutes plus one second, idle and polling respectively");
    }
}

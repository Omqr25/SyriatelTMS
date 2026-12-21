<?php

namespace Tests\Feature;

use App\Jobs\SendAccountCreatedEmailJob;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PasswordLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

final class A2AccountTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN = '/api/v1/auth/login';
    private const FORGOT = '/api/v1/auth/forgotPassword';
    private const RESET = '/api/v1/auth/reset-password';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jwt.secret' => bin2hex(random_bytes(48)), 'app.frontend_url' => 'https://portal.example.test']);
    }

    public function test_provisioned_supervisor_sets_a_password_once_from_the_actual_email(): void
    {
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        Role::firstOrCreate(['role' => 'SUPERVISOR']);
        $jwt = $this->postJson(self::LOGIN, ['email' => $hr->email, 'password' => '12345678'])->assertOk()->json('data.token');
        $email = 'supervisor+new@example.test';
        $this->postJson('/api/v1/trainer', [
            'name' => 'New supervisor', 'email' => $email, 'phone_number' => '0912345678',
            'department_id' => Department::factory()->create()->id,
        ], ['Authorization' => 'Bearer '.$jwt])->assertOk()->assertJsonMissingPath('data.password');

        $user = User::where('email', $email)->sole();
        $this->assertTrue($user->must_change_password);
        $this->assertNull($user->password);
        $job = new SendAccountCreatedEmailJob($user);
        $this->assertStringNotContainsString('password', serialize($job));
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame($email, $mail->getTo()[0]->getAddress());
        $html = $mail->getHtmlBody();
        $this->assertStringNotContainsString('Temporary Password', $html);
        $this->assertSame(1, preg_match('/href="([^"]+)"/', $html, $matches));
        $url = html_entity_decode($matches[1]);
        $this->assertStringStartsWith('https://portal.example.test/reset-password?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame($email, $params['email']);
        $this->assertSame('1', $params['activate']);
        $this->assertTrue(Password::tokenExists($user, $params['token']));
        $password = 'Chosen-private-password2';
        $body = ['email' => $email, 'token' => $params['token'], 'password' => $password, 'password_confirmation' => $password];
        $this->postJson(self::LOGIN, ['email' => $email, 'password' => $password])->assertUnauthorized();
        $this->postJson(self::RESET, $body)->assertOk()->assertJsonPath('data.session_version', 1);
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->postJson(self::RESET, $body)->assertStatus(410);
        $this->postJson(self::LOGIN, ['email' => $email, 'password' => $password])->assertOk();
        $this->travel(2)->minutes();
        dispatch_sync($job);
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_expired_activation_can_be_replaced_by_recovery(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        SendAccountCreatedEmailJob::dispatchSync($user);
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        preg_match('/href="([^"]+)"/', $mail->getHtmlBody(), $matches);
        parse_str(parse_url(html_entity_decode($matches[1]), PHP_URL_QUERY), $params);
        $this->travel(config('auth.passwords.users.expire') + 1)->minutes();
        $this->postJson(self::RESET, [
            'email' => $user->email, 'token' => $params['token'],
            'password' => 'Chosen-password2', 'password_confirmation' => 'Chosen-password2',
        ])->assertUnprocessable();
        $this->assertTrue($user->fresh()->must_change_password);
        $this->postJson(self::FORGOT, ['email' => $user->email])->assertOk();
        $this->assertCount(2, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_login_recovery_and_token_failures_do_not_disclose_membership(): void
    {
        $active = User::factory()->create();
        $inactive = User::factory()->create(['status' => 'inactive']);
        $unknown = 'missing@example.test';
        $login = $this->postJson(self::LOGIN, ['email' => $unknown, 'password' => 'wrong-password'])->assertUnauthorized()->json();
        $forgot = $this->postJson(self::FORGOT, ['email' => $unknown])->assertOk()->json();
        $reset = ['token' => 'invalid', 'password' => 'Chosen-password2', 'password_confirmation' => 'Chosen-password2'];
        $invalid = $this->postJson(self::RESET, ['email' => $unknown] + $reset)->assertUnprocessable()->json();
        foreach ([$inactive, $active, $active] as $user) {
            $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => $user === $inactive ? '12345678' : 'wrong-password'])
                ->assertUnauthorized()->assertExactJson($login);
            $this->postJson(self::FORGOT, ['email' => $user->email])->assertOk()->assertExactJson($forgot);
            $this->postJson(self::RESET, ['email' => $user->email] + $reset)->assertUnprocessable()->assertExactJson($invalid);
        }
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $inactive->email]);
    }

    public function test_production_blocks_log_mailers_including_failover_before_issuing_a_token(): void
    {
        $user = User::factory()->create();
        $this->app['env'] = 'production';
        foreach (['log', 'failover'] as $mailer) {
            config(['mail.default' => $mailer]);
            $this->postJson('https://localhost'.self::FORGOT, ['email' => $user->email])->assertStatus(500);
            $this->assertDatabaseCount('password_reset_tokens', 0);
        }
    }

    public function test_production_requires_https_and_does_not_trust_client_forwarding_headers(): void
    {
        $user = User::factory()->create();
        $this->app['env'] = 'production';
        $body = ['email' => $user->email, 'password' => '12345678'];
        $this->postJson('http://localhost'.self::LOGIN, $body, ['X-Forwarded-Proto' => 'https'])->assertForbidden();
        $this->get('http://localhost/reset-password')->assertForbidden();
        $this->postJson('https://localhost'.self::LOGIN, $body)->assertOk();
        $this->get('https://localhost/reset-password?activate=1')->assertOk()->assertSee('Activate Your Account');
        foreach (['http://portal.example.test', 'https://user@example.test', '//example.test', 'https://example.test/?next=x'] as $base) {
            config(['app.frontend_url' => $base]);
            $this->postJson('https://localhost'.self::FORGOT, ['email' => $user->email])->assertStatus(500);
            $this->assertDatabaseCount('password_reset_tokens', 0);
        }
        config(['app.frontend_url' => null, 'app.url' => 'http://localhost']);
        $this->postJson('https://localhost'.self::FORGOT, ['email' => $user->email])->assertStatus(500);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        config(['app.url' => 'https://api.example.test']);
        $this->postJson('https://localhost'.self::FORGOT, ['email' => $user->email])->assertOk();
        $message = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertStringContainsString('https://api.example.test/reset-password?', $message->getHtmlBody());
        config(['app.url' => 'http://localhost']);
        $this->app['env'] = 'local';
        $this->postJson('http://localhost'.self::LOGIN, $body)->assertOk();
        $this->assertStringStartsWith('http://localhost/reset-password?', PasswordLink::url($user, 'token'));
    }

    public function test_failed_activation_email_drops_undelivered_token_and_retries_visibly(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        $state = (object) ['attempts' => 0, 'failing' => true, 'sent' => 0];
        Mail::extend('flaky-test', static fn () => new class($state) extends AbstractTransport
        {
            public function __construct(private readonly object $state)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $this->state->attempts++;
                if ($this->state->failing) {
                    throw new TransportException('Simulated provider failure.');
                }
                $this->state->sent++;
            }

            public function __toString(): string
            {
                return 'flaky-test';
            }
        });
        config(['mail.mailers.flaky-test' => ['transport' => 'flaky-test'], 'mail.default' => 'flaky-test']);
        Mail::forgetMailers();

        foreach ([1, 2] as $expectedAttempts) {
            try {
                SendAccountCreatedEmailJob::dispatchSync($user);
                $this->fail('Expected delivery failure to propagate.');
            } catch (TransportException) {
            }
            $this->assertSame($expectedAttempts, $state->attempts);
            $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        }

        $state->failing = false;
        SendAccountCreatedEmailJob::dispatchSync($user);
        $this->assertSame(3, $state->attempts);
        $this->assertSame(1, $state->sent);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }
}

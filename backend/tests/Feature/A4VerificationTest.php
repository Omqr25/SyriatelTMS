<?php

namespace Tests\Feature;

use App\Models\{Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class A4VerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->sendFreshnessHeaders = false;
        config(['jwt.secret' => bin2hex(random_bytes(48))]);
    }

    private function headers(int $offset = 0): array
    {
        return ['X-Request-Timestamp' => (string) (now()->timestamp + $offset),
            'X-Request-Nonce' => bin2hex(random_bytes(16))];
    }

    private function credentials(): array
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        return ['email' => $user->email, 'password' => '12345678'];
    }

    #[TestWith(['login', 30])]
    #[TestWith(['forgotPassword', 12])]
    #[TestWith(['photo', 12])]
    public function test_default_budget_and_success_after_retry_after(string $action, int $limit): void
    {
        $body = $this->credentials();
        if ($action === 'photo') {
            $token = $this->postJson('/api/v1/auth/login', $body, $this->headers())->assertOk()->json('data.token');
            $this->withToken($token);
        }
        $send = fn () => match ($action) {
            'photo' => $this->post('/api/v1/profile/photo', ['image' => UploadedFile::fake()->image('portrait.png', 64, 64)],
                $this->headers() + ['Accept' => 'application/json']),
            'login' => $this->postJson('/api/v1/auth/login', $body, $this->headers()),
            'forgotPassword' => $this->postJson('/api/v1/auth/forgotPassword', ['email' => 'unknown@example.test'], $this->headers()),
        };
        for ($i = 0; $i < $limit; $i++) {
            $send()->assertOk();
        }
        $delay = $send()->assertTooManyRequests()->headers->get('Retry-After');
        $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/D', $delay);
        $this->assertSame('60', $delay);
        Carbon::setTestNow(now()->addSeconds((int) $delay + 1));
        $send()->assertOk();
    }

    public function test_raw_login_requires_both_headers_and_rejects_an_identical_valid_request(): void
    {
        $body = $this->credentials();
        $url = '/api/v1/auth/login';
        $headers = $this->headers();
        foreach ([[], ['X-Request-Timestamp' => $headers['X-Request-Timestamp']],
            ['X-Request-Nonce' => $headers['X-Request-Nonce']], $this->headers(-300), $this->headers(300)] as $bad) {
            $this->postJson($url, $body, $bad)->assertUnprocessable()->assertJsonPath('reason', 'invalid_freshness');
        }
        $this->assertDatabaseCount('security_audit_events', 0);
        $this->postJson($url, $body, $headers)->assertOk()->assertJsonStructure(['data' => ['token']]);
        $this->postJson($url, $body, $headers)->assertConflict()->assertJsonPath('reason', 'replayed_request');
        $this->assertDatabaseCount('security_audit_events', 1);
    }
}

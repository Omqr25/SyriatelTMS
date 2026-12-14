<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuestTurnstileTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/application';
    private const TOKEN = ['cf-turnstile-response' => 'single-use-token'];
    private const VERIFIED = ['success' => true, 'hostname' => 'guest.example.org', 'action' => 'trainee_register'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.turnstile' => ['secret' => 'test-secret', 'hostname' => 'guest.example.org']]);
        Http::preventStrayRequests();
    }

    public function test_bad_tokens_are_rejected_before_form_processing_and_throttle_precedes_cloudflare(): void
    {
        Http::fakeSequence()
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
            ->push(['success' => 'true'] + self::VERIFIED)
            ->push(['hostname' => 'elsewhere.example.org'] + self::VERIFIED)
            ->push(['action' => 'login'] + self::VERIFIED)
            ->push(['success' => true]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::URL, self::TOKEN)->assertUnprocessable()
                ->assertOnlyJsonValidationErrors('cf-turnstile-response');
        }

        $this->postJson(self::URL, self::TOKEN)->assertTooManyRequests();
        Http::assertSentCount(5);
        $this->assertDatabaseCount('applications', 0);
    }

    public function test_invalid_input_and_missing_configuration_make_no_external_calls(): void
    {
        Http::fake();
        foreach (['', ['invalid'], str_repeat('x', 2049)] as $value) {
            $this->postJson(self::URL, ['cf-turnstile-response' => $value])->assertUnprocessable();
        }
        config(['services.turnstile.secret' => null]);
        $this->postJson(self::URL, self::TOKEN)->assertServiceUnavailable();
        Http::assertNothingSent();
    }

    public function test_verification_fails_closed_on_network_errors(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $this->postJson(self::URL, self::TOKEN)->assertServiceUnavailable();
    }
}

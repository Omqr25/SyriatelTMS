<?php

namespace Tests\Feature;

use App\Services\Training\GuestApplicationSession;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class GuestTurnstileTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/application/verify';
    private const TOKEN = ['cf-turnstile-response' => 'single-use-token'];
    private const VERIFIED = ['success' => true, 'hostname' => 'guest.example.org', 'action' => 'trainee_register'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.turnstile' => ['secret' => 'test-secret', 'hostname' => 'guest.example.org']]);
        Http::preventStrayRequests();
    }

    public function test_form_questions_and_uploads_require_a_current_session(): void
    {
        $this->freezeTime();
        $form = '/api/v1/training_program/openProgram?include=application_form';
        $this->getJson($form)->assertForbidden();
        $this->postJson('/api/v1/application', self::TOKEN)->assertForbidden();
        Http::fake(['*' => Http::response(self::VERIFIED)]);
        $token = $this->postJson(self::URL, self::TOKEN)->assertOk()->assertExactJsonStructure(['session'])->json('session');
        $this->assertDatabaseHas('guest_application_sessions', ['token_hash' => hash('sha256', $token)]);
        $headers = ['X-Application-Session' => $token];

        $this->travel(59)->minutes();
        $this->getJson($form, $headers)->assertNotFound();
        $this->postJson('/api/v1/application', [], $headers)->assertUnprocessable();
        $this->travel(1)->minute();
        $this->getJson($form, $headers)->assertForbidden();
        $this->postJson('/api/v1/application', [], $headers)->assertForbidden()
            ->assertJsonPath('reason', 'application_verification_required');
        Http::assertSentCount(1);
    }

    public function test_only_one_request_can_consume_a_session_even_if_both_pass_the_initial_check(): void
    {
        $token = GuestApplicationSession::issue();
        GuestApplicationSession::check($token);
        GuestApplicationSession::check($token);
        DB::beginTransaction();
        GuestApplicationSession::consume($token);
        DB::rollBack();
        GuestApplicationSession::check($token);
        DB::transaction(fn () => GuestApplicationSession::consume($token));

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);
        DB::transaction(fn () => GuestApplicationSession::consume($token));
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
        Log::spy();
        Http::fake(['*' => Http::failedConnection()]);
        $this->postJson(self::URL, self::TOKEN)->assertServiceUnavailable();
        Log::shouldHaveReceived('warning')->once()->with(
            'Turnstile verification unavailable.',
            \Mockery::on(fn (array $context) => ($context['reason'] ?? null) === 'connection_failed'
                && array_keys($context) === ['reason', 'exception']),
        );
    }

    public function test_invalid_provider_secret_is_logged_without_returning_a_session(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-secret']])]);

        $this->postJson(self::URL, self::TOKEN)->assertServiceUnavailable()->assertJsonMissingPath('session');
        Log::shouldHaveReceived('warning')->once()->with('Turnstile verification unavailable.', ['reason' => 'invalid_secret']);
        $this->assertDatabaseCount('guest_application_sessions', 0);
    }

    public function test_session_storage_failure_after_verification_returns_unavailable_without_leaking_details(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response(self::VERIFIED)]);
        $cause = new \PDOException('private database details');
        $cause->errorInfo = ['42S02', 1146, 'private database details'];
        DB::partialMock()->shouldReceive('table')->once()->with('guest_application_sessions')
            ->andThrow(new QueryException('mysql', 'insert into guest_application_sessions values (?)', ['private-binding'], $cause));

        $this->postJson(self::URL, self::TOKEN)->assertServiceUnavailable()
            ->assertJsonMissingPath('session')->assertDontSee('private database details')->assertDontSee('private-binding');
        Log::shouldHaveReceived('warning')->once()->with('Turnstile verification unavailable.', [
            'reason' => 'session_storage_failed', 'sqlstate' => '42S02', 'driver_code' => 1146,
        ]);
    }
}

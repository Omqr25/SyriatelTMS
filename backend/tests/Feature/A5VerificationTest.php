<?php

namespace Tests\Feature;

use App\Models\TrainingProgram;
use App\Services\Training\GuestApplicationSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

final class A5VerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_negotiation_and_removed_diagnostics(): void
    {
        $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
        $this->get('/up')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertFileDoesNotExist(public_path('fcm-token-test.html'));
        $this->postJson('/resend/webhook', ['type' => 'email.sent'])->assertNotFound();
    }

    public function test_user_agent_neither_grants_nor_blocks_access(): void
    {
        $this->sendFreshnessHeaders = false;
        foreach (['', 'Mozilla/5.0 Chrome/111.0', 'UnknownClient/1'] as $agent) {
            $headers = ['User-Agent' => $agent, 'X-Request-Timestamp' => (string) now()->timestamp];
            $this->getJson('/api/health-check', ['User-Agent' => $agent])->assertOk()->assertExactJson(['status' => 'ok']);
            $this->getJson('/api/v1/gallery', $headers)->assertOk();
            $this->getJson('/api/v1/notification/unread-count', $headers)->assertUnauthorized();
            $this->getJson('/api/v1/training_program/openProgram?include=application_form', $headers)
                ->assertForbidden()->assertExactJson(['reason' => 'application_verification_required']);
        }
    }

    public function test_guest_session_expires_and_consumption_cannot_be_replayed(): void
    {
        $this->freezeSecond();
        TrainingProgram::factory()->create([
            'application_start_date' => today()->subDay(), 'application_end_date' => today()->addDays(2),
            'start_date' => today()->addDays(3), 'end_date' => today()->addMonth(),
        ]);
        $path = '/api/v1/training_program/openProgram?include=application_form';
        $session = GuestApplicationSession::issue();
        $headers = ['X-Application-Session' => $session];
        $this->getJson($path, $headers)->assertOk()->assertJsonPath('data.application_form', null);
        $this->postJson('/api/v1/application', [], $headers)->assertUnprocessable();
        $this->getJson($path, $headers)->assertOk();
        GuestApplicationSession::consume($session);
        $this->getJson($path, $headers)->assertForbidden();
        $this->postJson('/api/v1/application', [], $headers)->assertForbidden();
        $fresh = ['X-Application-Session' => GuestApplicationSession::issue()];
        $this->travel(60)->minutes();
        $this->getJson($path, $fresh)->assertForbidden();
        $this->postJson('/api/v1/application', [], $fresh)->assertForbidden();
        $this->assertDatabaseCount('applications', 0);
    }

    public function test_unsigned_storage_and_expired_uploads_are_denied(): void
    {
        $this->freezeSecond();
        $path = 'a5-'.bin2hex(random_bytes(12));
        $this->get("/storage/$path")->assertForbidden();
        $this->put("/storage/$path?upload=1")->assertForbidden();
        $expired = URL::temporarySignedRoute('storage.local.upload', now()->subMinute(),
            ['path' => $path, 'upload' => 1], absolute: false);
        $this->put($expired)->assertForbidden();
    }

    public function test_raw_reset_requires_freshness_and_denies_duplicate_nonce(): void
    {
        $this->sendFreshnessHeaders = false;
        $path = '/api/v1/auth/reset-password';
        $this->get('/reset-password')->assertOk();
        $this->postJson($path)->assertUnprocessable()->assertJsonPath('reason', 'invalid_freshness');
        $headers = ['X-Request-Timestamp' => (string) now()->timestamp, 'X-Request-Nonce' => bin2hex(random_bytes(16))];
        $this->postJson($path, [], $headers)->assertUnprocessable()->assertJsonValidationErrors(['email', 'token', 'password']);
        $this->postJson($path, [], $headers)->assertConflict()->assertJsonPath('reason', 'replayed_request');
    }
}

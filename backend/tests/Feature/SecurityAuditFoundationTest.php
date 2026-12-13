<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\IngestApplicationCvJob;
use App\Jobs\RunAllocationJob;
use App\Jobs\SyncPositionEmbeddingJob;
use App\Services\Audit\AuditRequestContext;
use App\Services\Audit\AuditWriter;
use App\Services\MatchingServiceClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class SecurityAuditFoundationTest extends TestCase
{
    private function migrateAuditTable(): object
    {
        $migration = require database_path('migrations/2026_12_13_000001_create_security_audit_events.php');
        $migration->up();

        return $migration;
    }

    public function test_audit_row_uses_utc_historical_ids_and_only_safe_metadata(): void
    {
        $this->migrateAuditTable();
        $this->travelTo(now('Asia/Damascus')->setDateTime(2026, 12, 13, 1, 0));
        $writer = app(AuditWriter::class);
        $id = $writer->record('update', 'success', 'training_program', 90, 42, UserRole::TRAINING_TEAM, 90, [
            'http_status' => 200,
            'revision' => 2,
            'previous_revision' => ['token' => 'private-token'],
            'artifact_part' => 'a-cookie',
            'affected_count' => -1,
            'password' => 'private-password',
            'email' => 'name@example.test',
            'url' => '/reset-password?token=private-token',
        ]);

        $event = DB::table('security_audit_events')->find($id);
        $this->assertTrue(Str::isUlid($id));
        $this->assertSame('2026-12-12 22:00:00.000000', $event->occurred_at);
        $this->assertSame(42, $event->actor_id);
        $this->assertSame('user', $event->actor_type);
        $this->assertSame('HR', $event->actor_role);
        $this->assertSame('training_program', $event->resource_type);
        $this->assertSame('90', $event->resource_id);
        $this->assertSame(90, $event->program_id);
        $this->assertNull($event->os_username);
        $this->assertNull($event->computer_name);
        $this->assertSame(['http_status' => 200, 'revision' => 2], json_decode($event->metadata, true));
        $this->assertSame([], Schema::getForeignKeys('security_audit_events'));
        $this->assertTrue(Schema::hasIndex('security_audit_events', ['request_id']));
        $this->assertTrue(Schema::hasIndex('security_audit_events', ['resource_type', 'resource_id', 'occurred_at']));

        $this->expectException(InvalidArgumentException::class);
        $writer->record('download', 'success', 'attachment', '/private/original.pdf');
    }

    public function test_mutation_events_rollback_and_failure_events_can_be_written_independently(): void
    {
        $migration = $this->migrateAuditTable();
        $writer = app(AuditWriter::class);

        DB::beginTransaction();
        $writer->record('update', 'success', 'account', 41);
        $this->assertDatabaseCount('security_audit_events', 1);
        DB::rollBack();
        $this->assertDatabaseCount('security_audit_events', 0);

        $writer->record('login', 'failure', 'account');
        $this->assertDatabaseHas('security_audit_events', [
            'action' => 'login', 'outcome' => 'failure', 'actor_type' => 'anonymous', 'actor_id' => null,
        ]);

        $this->expectExceptionMessage('Cannot roll back a populated security audit table.');
        $migration->down();
    }

    public function test_http_ignores_spoofed_headers_passes_the_id_to_matching_and_cleans_up(): void
    {
        $this->migrateAuditTable();
        config(['services.matching.url' => 'https://matching.test', 'services.matching.api_key' => 'test-key']);
        Http::fake(['matching.test/*' => Http::response(['status' => 'ready'])]);
        Route::get('/api/test/audit-context', function () {
            app(MatchingServiceClient::class)->ready();
            app(AuditWriter::class)->record('view', 'success', 'training_program', 90);

            return response()->json(['ok' => true], headers: ['X-Request-ID' => 'untrusted-response-id']);
        });

        $request = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->getJson('/api/test/audit-context', [
            'X-Request-ID' => 'aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa',
            'X-Forwarded-For' => '198.51.100.3',
            'Forwarded' => 'for=198.51.100.4',
        ])->assertOk();
        $id = $request->headers->get('X-Request-ID');
        $this->assertTrue(Str::isUuid($id, 4));
        $this->assertNotSame('aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa', $id);
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-Request-ID', $id));
        $this->assertDatabaseHas('security_audit_events', ['request_id' => $id, 'source_ip' => '192.0.2.10']);
        $this->assertNull(app(AuditRequestContext::class)->requestId);

        $next = $this->getJson('/api/test/audit-context')->assertOk();
        $this->assertNotSame($id, $next->headers->get('X-Request-ID'));
        $this->assertNull(app(AuditRequestContext::class)->sourceIp);
    }

    public function test_matching_jobs_serialize_only_the_id_and_restore_context_after_an_exception(): void
    {
        $context = app(AuditRequestContext::class);
        $firstId = (string) Str::uuid();
        $parentId = (string) Str::uuid();
        $jobs = $context->run($firstId, '192.0.2.10', fn () => [
            new IngestApplicationCvJob(1), new RunAllocationJob(2), new SyncPositionEmbeddingJob(3, 'rev'),
        ]);

        foreach ($jobs as $job) {
            $payload = serialize($job);
            $this->assertStringContainsString($firstId, $payload);
            $this->assertStringNotContainsString('192.0.2.10', $payload);
            $restored = unserialize($payload);

            $context->run($parentId, '192.0.2.20', function () use ($restored, $context, $firstId, $parentId) {
                try {
                    $restored->middleware()[0]($restored, function () use ($context, $firstId) {
                        $this->assertSame($firstId, $context->requestId);
                        $this->assertNull($context->sourceIp);

                        throw new RuntimeException('worker failed');
                    });
                    $this->fail('The exception should propagate.');
                } catch (RuntimeException $exception) {
                    $this->assertSame('worker failed', $exception->getMessage());
                }
                $this->assertSame($parentId, $context->requestId);
                $this->assertSame('192.0.2.20', $context->sourceIp);
            });
            $this->assertNull($context->requestId);
        }

        $next = new RunAllocationJob(4);
        $next->middleware()[0]($next, function () use ($context, $firstId) {
            $this->assertTrue(Str::isUuid($context->requestId, 4));
            $this->assertNotSame($firstId, $context->requestId);
        });
        $this->assertNull($context->requestId);
    }

    public function test_b1_error_response_retains_correlation_without_diagnostics(): void
    {
        Route::get('/api/test/audit-error', fn () => abort(503, 'private', ['Retry-After' => '30', 'X-Debug' => 'private']));

        $response = $this->getJson('/api/test/audit-error', ['Accept-Language' => 'ar']);
        $response->assertStatus(503)
            ->assertExactJson(['message' => __('messages.error.server_error', [], 'ar')])
            ->assertHeader('Retry-After', '30')
            ->assertHeaderMissing('X-Debug');
        $this->assertTrue(Str::isUuid($response->headers->get('X-Request-ID'), 4));
        $this->assertNull(app(AuditRequestContext::class)->requestId);
    }
}

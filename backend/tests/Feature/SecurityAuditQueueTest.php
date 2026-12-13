<?php

namespace Tests\Feature;

use App\Jobs\SyncPositionEmbeddingJob;
use App\Models\Department;
use App\Models\TrainingProgram;
use App\Services\Audit\AuditRequestContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionProperty;
use Tests\TestCase;

class SecurityAuditQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_retains_correlation_across_retries_for_new_and_legacy_jobs(): void
    {
        config(['services.matching.url' => 'https://matching.test', 'services.matching.api_key' => 'test-key']);
        Http::preventStrayRequests();

        $context = app(AuditRequestContext::class);
        $position = TrainingProgram::factory()->create()->positions()->make([
            'title' => 'Networks',
            'department_id' => Department::factory()->create()->id,
            'max_seats' => 3,
        ]);
        $position->resetEmbedding();
        $position->saveQuietly();

        $requestId = (string) Str::uuid();
        $callerId = (string) Str::uuid();
        $expectedId = null;
        $attempts = 0;
        Http::fake(['matching.test/*' => function (Request $request) use (&$expectedId, $context, $position, &$attempts) {
            $this->assertTrue($request->hasHeader('X-Request-ID', $expectedId));
            $this->assertSame($expectedId, $context->requestId);
            $this->assertNull($context->sourceIp);

            return Http::response(++$attempts === 1 ? ['invalid' => true] : [
                'position_id' => (string) $position->id,
                'vectors' => ['skills' => [1], 'academic' => [1], 'practical' => [1]],
                'model_version' => 'test-model',
            ]);
        }]);

        foreach ([false, true] as $legacy) {
            $position->resetEmbedding();
            $position->saveQuietly();
            $job = $context->run($requestId, '192.0.2.10', fn () => new SyncPositionEmbeddingJob(
                $position->id, $position->embedding_revision,
            ));
            $job->backoff = [0];
            if ($legacy) {
                (new ReflectionProperty($job, 'auditRequestId'))->setValue($job, null);
            }

            // Write the real database payload inside the test transaction.
            Bus::dispatch($job->beforeCommit());
            $payload = json_decode(DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
            $expectedId = $legacy ? $payload['uuid'] : $requestId;
            $this->assertTrue(Str::isUuid($expectedId, 4));
            $this->assertStringNotContainsString('192.0.2.10', $payload['data']['command']);
            if ($legacy) {
                $this->assertStringNotContainsString('auditRequestId', $payload['data']['command']);
            }

            $attempts = 0;

            $worker = app('queue.worker');
            $options = new WorkerOptions(sleep: 0);
            $worker->runNextJob('matching', 'matching', $options);
            $this->assertSame(1, (int) DB::table('jobs')->value('attempts'));
            $this->assertSame('pending', $position->refresh()->embedding_status);
            $this->assertNull($context->requestId);

            $context->run($callerId, '192.0.2.20', function () use ($worker, $options, $context, $callerId) {
                $worker->runNextJob('matching', 'matching', $options);
                $this->assertSame($callerId, $context->requestId);
                $this->assertSame('192.0.2.20', $context->sourceIp);
            });
            $this->assertSame(2, $attempts);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertSame('completed', $position->refresh()->embedding_status);
            $this->assertNull($context->requestId);
            $this->assertNull($context->sourceIp);
        }
    }
}

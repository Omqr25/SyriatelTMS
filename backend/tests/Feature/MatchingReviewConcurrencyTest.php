<?php

namespace Tests\Feature;

use App\Models\PositionDefinition;
use App\Services\Matching\ProgramPositions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\IsolatedTestDatabase;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

class MatchingReviewConcurrencyTest extends TestCase
{
    use MatchingReviewFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires isolated MySQL and CLI PCNTL.');
        }
        IsolatedTestDatabase::verify($this->app);
        $this->artisan('migrate')->assertSuccessful();
        $this->fixtures();
    }

    public function test_only_one_reviewer_can_resolve_the_same_version(): void
    {
        $other = $this->reviewer();
        $case = $this->assess();
        $path = "$this->url/reviews/{$case['id']}";
        $body = $this->body($case);

        $this->race(fn () => $this->postJson("$path/approve", $body), function () use ($other, $path, $body) {
            $this->actingAs($other, 'api');

            return $this->postJson("$path/decline", $body);
        });
        $event = DB::table('matching_decisions')->where('case_id', $case['id'])->sole();
        $this->assertSame('approve', $event->action);
        $this->assertSame($this->hr->id, $event->actor_id);
    }

    public function test_concurrent_publications_cannot_fork_the_registry(): void
    {
        $publisher = $this->reviewer();
        config(['services.matching.review_programs' => (string) $this->program->id,
            'services.matching.publishers' => (string) $publisher->id]);
        Http::fake(['*/allocations/registry' => fn ($r) => Http::response([
            'registry_version' => $r['registry_version'],
            'concepts' => [['id' => 'major.ai', 'revision' => 1, 'status' => 'approved', 'aliases' => []]],
        ])]);
        $path = "$this->url/terminology";
        foreach (['Synthetic A', 'Synthetic B'] as $alias) {
            $ids[] = $this->postJson($path, ['action' => 'alias', 'base' => 'test-v1', 'concept' => 'major.ai',
                'aliases' => [$alias], 'reason' => 'Fixture'])->assertOk()->json('data.id');
        }
        $this->actingAs($publisher, 'api');
        foreach ($ids as $id) {
            $token = $this->postJson($path, ['action' => 'preview', 'proposal' => $id])->assertOk()->json('data.confirmation');
            $requests[] = ['action' => 'publish', 'proposal' => $id, 'confirmation' => $token];
        }
        $this->race(fn () => $this->postJson($path, $requests[0]), fn () => $this->postJson($path, $requests[1]));
        $this->assertSame($ids[0], DB::table('matching_terminology')->whereNotNull('published_from')->sole()->id);
    }

    public function test_concurrent_population_creates_only_one_snapshot(): void
    {
        $definition = new PositionDefinition([
            'department_id' => $this->position->department_id, 'title' => 'Networks',
            'description' => 'Network planning', 'max_seats' => 3,
        ]);
        $definition->created_by = $definition->updated_by = $this->hr->id;
        $definition->saveQuietly();
        $populate = function () {
            app(ProgramPositions::class)->populate($this->program->id);

            return \Illuminate\Testing\TestResponse::fromBaseResponse(response()->json([]));
        };
        try {
            $this->race($populate, $populate, bothSucceed: true);
            $this->assertSame(1, $this->program->positions()->where('position_definition_id', $definition->id)->count());
        } finally {
            $definition->forceFill(['archived_at' => now()])->save();
        }
    }

    private function race(callable $first, callable $second, bool $bothSucceed = false): void
    {
        DB::disconnect();
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);
        if (! $pid) {
            fclose($parent);
            stream_set_timeout($child, 15);
            if (fgets($child) !== "go\n") {
                exit(1);
            }
            DB::connection()->beforeExecuting(static function ($sql) use ($child) {
                static $signalled = false;
                if (! $signalled && str_contains($sql, 'training_programs') && str_contains($sql, 'for update')) {
                    $signalled = true;
                    fwrite($child, "locking\n");
                }
            });
            $response = $second();
            if ($bothSucceed) {
                exit($response->isOk() ? 0 : 2);
            }
            exit($response->status() === 409 && $response->json('data.reason') === 'review_stale' ? 0 : 2);
        }
        fclose($child);
        stream_set_timeout($parent, 15);
        try {
            DB::transaction(function () use ($first, $parent) {
                $first()->assertOk();
                fwrite($parent, "go\n");
                $this->assertSame("locking\n", fgets($parent));
                $deadline = microtime(true) + 5;
                do {
                    $waiting = DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w
                        JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
                        WHERE l.OBJECT_SCHEMA = ? AND l.OBJECT_NAME = ?', [DB::getDatabaseName(), 'training_programs'])->n;
                    if ($waiting) {
                        break;
                    }
                    usleep(25000);
                } while (microtime(true) < $deadline);
                $this->assertGreaterThan(0, $waiting);
            });
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
    }
}

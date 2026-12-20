<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

class MatchingReviewConcurrencyTest extends TestCase
{
    use MatchingReviewFixtures;

    public function test_only_one_reviewer_can_resolve_the_same_version(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires isolated MySQL and CLI PCNTL.');
        }
        IsolatedTestDatabase::verify($this->app);
        $this->artisan('migrate')->assertSuccessful();
        $this->fixtures();
        $other = $this->reviewer();
        $case = $this->assess();
        $path = "$this->url/reviews/{$case['id']}";
        $body = $this->body($case);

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
            $this->actingAs($other, 'api');
            DB::connection()->beforeExecuting(static function ($sql) use ($child) {
                if (str_contains($sql, 'training_programs') && str_contains($sql, 'for update')) {
                    fwrite($child, "locking\n");
                }
            });
            $response = $this->postJson("$path/decline", $body);
            exit($response->status() === 409 && $response->json('data.reason') === 'review_stale' ? 0 : 2);
        }
        fclose($child);
        stream_set_timeout($parent, 15);
        try {
            DB::transaction(function () use ($path, $body, $parent) {
                $this->postJson("$path/approve", $body)->assertOk();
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
        $event = DB::table('matching_decisions')->where('case_id', $case['id'])->sole();
        $this->assertSame('approve', $event->action);
        $this->assertSame($this->hr->id, $event->actor_id);
    }
}

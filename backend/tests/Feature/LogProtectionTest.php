<?php

namespace Tests\Feature;

use App\Models\EnglishScoreImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class LogProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_populated_tables_block_rollback_before_any_ddl(): void
    {
        DB::table('training_program_audits')->insert([
            'training_program_id' => 1, 'actor_id' => 1, 'action' => 'created', 'created_at' => now(),
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'legacy',
        ]);

        DB::connection()->beforeExecuting(function ($sql) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(drop|alter|truncate|create)\b/i', $sql);
        });
        foreach ([
            'training_program_audits' => '2026_11_18_000004_add_training_program_management',
            'failed_jobs' => '0001_01_01_000002_create_jobs_table',
        ] as $table => $file) {
            $migration = require database_path("migrations/$file.php");
            try {
                $migration->down();
                $this->fail("Rollback should refuse populated $table");
            } catch (RuntimeException $error) {
                $this->assertSame("Cannot roll back a populated $table table.", $error->getMessage());
            }
            $this->assertDatabaseCount($table, 1);
        }
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('job_batches'));
        $this->assertTrue(Schema::hasTable('training_program_calendar'));
        $this->assertDatabaseHas('failed_jobs', ['exception' => 'legacy']);
    }

    public function test_only_old_unconfirmed_import_previews_are_pruned(): void
    {
        $fields = ['program_name' => 'Test', 'uploader_name' => 'Test', 'file_name' => 'test.xlsx', 'summary' => []];
        $old = ['expires_at' => now()->subDays(2)];
        $preview = EnglishScoreImport::create($fields + $old);
        $confirmed = EnglishScoreImport::create($fields + $old + ['confirmed_at' => now()]);
        $recent = EnglishScoreImport::create($fields + ['expires_at' => now()->subHour()]);
        $this->assertSame(1, (new EnglishScoreImport)->pruneAll());
        $this->assertModelMissing($preview);
        $this->assertModelExists($confirmed);
        $this->assertModelExists($recent);
    }

    public static function queues(): array
    {
        return [
            ['database', 'default'], ['matching', 'matching'],
            ['certificates', 'certificates'], ['applicant_exports', 'applicant-exports'],
        ];
    }

    #[DataProvider('queues')]
    public function test_failed_job_is_redacted_and_retried_on_original_queue(string $connection, string $queue): void
    {
        RetryProbe::$attempts = 0;
        Queue::connection($connection)->pushOn($queue, (new RetryProbe)->beforeCommit());
        $table = config("queue.connections.$connection.table");
        $payload = DB::table($table)->value('payload');
        $uuid = json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['uuid'];

        $this->artisan('queue:work', [
            'connection' => $connection, '--queue' => $queue, '--once' => true, '--tries' => 1, '--sleep' => 0,
        ])->assertSuccessful();
        $this->assertDatabaseHas('failed_jobs', compact('uuid', 'connection', 'queue', 'payload') + ['exception' => 'JOB_FAILED']);
        $this->assertDatabaseCount($table, 0);

        $this->artisan('queue:retry', ['id' => [$uuid]])->assertSuccessful();
        $this->assertDatabaseCount('failed_jobs', 0);
        app('queue.worker')->runNextJob($connection, $queue, new WorkerOptions(sleep: 0));
        $this->assertSame(2, RetryProbe::$attempts);
        $this->assertDatabaseCount($table, 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }
}

final class RetryProbe implements ShouldQueue
{
    use Queueable;

    public static int $attempts;

    public function handle(): void
    {
        if (++self::$attempts === 1) {
            throw new RuntimeException('private-diagnostic', previous: new RuntimeException('private-binding'));
        }
    }
}

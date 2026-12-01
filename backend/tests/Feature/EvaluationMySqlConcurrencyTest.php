<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Department;
use App\Models\Evaluation;
use App\Models\Role;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Evaluation\EvaluationCatalog;
use App\Services\Evaluation\EvaluationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class EvaluationMySqlConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires explicitly isolated MySQL to verify InnoDB locking.');
        }
        IsolatedTestDatabase::verify($this->app);
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    public function test_mysql_migration_round_trip_preserves_legacy_rows_and_foreign_keys(): void
    {
        [, $trainee] = $this->assignedTrainee();
        $evaluation = $trainee->evaluation()->create(['trainer_id' => $trainee->trainer_id, 'score' => '87.50']);
        $criterion = $evaluation->criteria()->create(['name' => 'Legacy criterion', 'score' => '87.50']);
        $migration = require database_path('migrations/2026_12_01_080000_add_evaluation_catalog_and_snapshots.php');

        $migration->down();
        try {
            $this->assertFalse(Schema::hasTable('evaluation_criteria'));
            $this->assertDatabaseHas('evaluations', ['id' => $evaluation->id, 'score' => '87.50']);
            $this->assertDatabaseHas('criterias', ['id' => $criterion->id, 'name' => 'Legacy criterion']);
            $this->assertTrue(Schema::hasIndex('evaluations', 'evaluations_trainee_id_foreign'));
            $this->assertTrue(Schema::hasIndex('criterias', 'criterias_evaluation_id_foreign'));
        } finally {
            $migration->up();
        }

        $this->assertDatabaseHas('evaluations', ['id' => $evaluation->id, 'score' => '87.50', 'overall_rating' => null]);
        $this->assertDatabaseHas('criterias', ['id' => $criterion->id, 'catalog_criterion_id' => null]);
        $evaluation->delete();
    }

    public function test_request_migration_preserves_legacy_rows_and_refuses_unsafe_rollback(): void
    {
        [, $trainee] = $this->assignedTrainee();
        $migration = require database_path('migrations/2026_12_01_090000_enforce_reevaluation_request_integrity.php');
        $request = $trainee->reevaluationRequest()->create(['status' => 'pending', 'reason' => 'Preserve this legacy request.']);
        $migration->down();
        $this->assertDatabaseHas('reevaluation_requests', ['id' => $request->id, 'status' => 'pending']);

        $duplicate = DB::table('reevaluation_requests')->insertGetId([
            'trainee_id' => $trainee->id, 'reason' => 'Preserve this duplicate for manual review.', 'status' => 'pending',
        ]);
        try {
            $migration->up();
            $this->fail('Existing duplicates must block migration.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Duplicate re-evaluation requests', $error->getMessage());
            $this->assertFalse(Schema::hasColumn('reevaluation_requests', 'decision_actor_id'));
            $this->assertDatabaseHas('reevaluation_requests', ['id' => $duplicate]);
        } finally {
            DB::table('reevaluation_requests')->where('id', $duplicate)->delete();
            $migration->up();
        }
        try {
            $request->update(['status' => 'expired']);
            $migration->down();
            $this->fail('Expired rows must block incompatible rollback.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('roll forward', $error->getMessage());
            $this->assertDatabaseHas('reevaluation_requests', ['id' => $request->id, 'status' => 'expired']);
        } finally {
            $request->delete();
        }
    }

    public function test_catalog_lock_prevents_existing_row_changes_and_phantom_inserts(): void
    {
        $prototype = (array) DB::table('evaluation_criteria')->first();
        unset($prototype['id']);
        $inactive = DB::table('evaluation_criteria')->insertGetId(array_replace($prototype, [
            'code' => 'concurrency_inactive_fixture',
            'is_active' => false,
        ]));

        $primary = DB::getDefaultConnection();
        config(['database.connections.catalog_writer' => config("database.connections.{$primary}")]);
        IsolatedTestDatabase::verify($this->app, 'catalog_writer');
        $writer = DB::connection('catalog_writer');
        $writer->statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            DB::transaction(function () use ($inactive, $prototype, $writer) {
                app(EvaluationCatalog::class)->result($this->payload());
                $mutations = [
                    'edit active weight' => fn () => $writer->table('evaluation_criteria')->where('id', 1)->update(['weight' => 3]),
                    'activate inactive row' => fn () => $writer->table('evaluation_criteria')->where('id', $inactive)->update(['is_active' => true]),
                    'insert into the final gap' => fn () => $writer->table('evaluation_criteria')->insert(array_replace($prototype, [
                        'code' => 'blocked_insert_fixture',
                    ])),
                ];
                foreach ($mutations as $operation => $mutate) {
                    try {
                        $mutate();
                        $this->fail("Catalog writer acquired the lock for {$operation}.");
                    } catch (QueryException $error) {
                        $this->assertSame(1205, (int) $error->errorInfo[1], $operation);
                    }
                }
            });
            $this->assertSame(1, $writer->table('evaluation_criteria')->where('id', $inactive)->update(['is_active' => true]));
            $this->assertContains($inactive, array_column(app(EvaluationCatalog::class)->form()['criteria'], 'id'));
        } finally {
            $writer->table('evaluation_criteria')->where('id', $inactive)->delete();
            DB::purge('catalog_writer');
        }
    }

    public function test_concurrent_initial_submissions_produce_only_one_result(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires CLI PCNTL to start two independent submitters.');
        }

        [$supervisor, $trainee] = $this->assignedTrainee();
        $payload = $this->payload();
        $create = fn () => app(EvaluationService::class)->create($supervisor, $trainee->id, $payload);
        $this->assertSame([0, 2], $this->race([$create, $create]));
        $evaluation = Evaluation::where('trainee_id', $trainee->id)->sole();
        $this->assertSame(7, $evaluation->criteria()->count());
        $this->assertSame('80.00', $evaluation->score);
        $evaluation->delete();
    }

    public function test_mysql_previous_snapshot_order_can_miss_a_committed_request(): void
    {
        [, $trainee] = $this->assignedTrainee();
        $evaluation = $trainee->evaluation()->create(['trainer_id' => $trainee->trainer_id, 'score' => 80]);
        $connection = DB::getDefaultConnection();
        config(['database.connections.request_writer' => config("database.connections.{$connection}")]);
        IsolatedTestDatabase::verify($this->app, 'request_writer');
        $writer = DB::connection('request_writer');
        try {
            DB::transaction(function () use ($writer, $trainee, $evaluation) {
                // In the old service, lazy loading user->trainee performed this ordinary first read.
                $this->assertNotNull($trainee->user->trainee()->first());
                $writer->table('reevaluation_requests')->insert([
                    'trainee_id' => $trainee->id, 'trainer_id' => $trainee->trainer_id,
                    'evaluation_id' => $evaluation->id, 'status' => 'pending', 'reason' => 'Concurrent submission.',
                ]);
                Trainee::lockForUpdate()->findOrFail($trainee->id);
                $this->assertNull($trainee->reevaluationRequest()->first());
                $this->assertNotNull($trainee->reevaluationRequest()->lockForUpdate()->first());
            });
        } finally {
            $writer->table('reevaluation_requests')->where('trainee_id', $trainee->id)->delete();
            $evaluation->delete();
            DB::purge('request_writer');
        }
    }

    public function test_concurrent_requests_and_conflicting_decisions_have_one_winner(): void
    {
        [$supervisor, $trainee] = $this->assignedTrainee();
        $trainee->user->roles()->attach(Role::firstOrCreate(['role' => 'TRAINEE']));
        $evaluation = $trainee->evaluation()->create(['trainer_id' => $trainee->trainer_id, 'score' => 80]);
        $submit = function () use ($trainee) {
            auth('api')->setUser($trainee->user);
            app(EvaluationService::class)->requestReevaluate('Please review my evaluation.');
        };
        $this->assertSame([0, 2], $this->race([$submit, $submit]));
        $request = $trainee->reevaluationRequest()->sole();
        $payload = $this->payload();
        $decide = function (array $body) use ($supervisor, $request) {
            auth('api')->setUser($supervisor);
            app(EvaluationService::class)->decide($request->id, $body);
        };
        $this->assertSame([0, 2], $this->race([
            fn () => $decide(['decision' => 'accepted'] + $payload),
            fn () => $decide(['decision' => 'rejected', 'decision_note' => 'Original result stands']),
        ]));
        $accepted = $request->fresh()->status->value === 'accepted';
        $this->assertContains($request->fresh()->status->value, ['accepted', 'rejected']);
        $this->assertSame($accepted ? 7 : 0, $evaluation->criteria()->count());
        $request->delete();
        $evaluation->delete();
    }

    public function test_expiration_and_decision_share_a_program_lock(): void
    {
        [$supervisor, $trainee] = $this->assignedTrainee();
        $evaluation = $trainee->evaluation()->create(['trainer_id' => $trainee->trainer_id, 'score' => 80]);
        $request = $trainee->reevaluationRequest()->create([
            'trainer_id' => $trainee->trainer_id, 'evaluation_id' => $evaluation->id,
            'status' => 'pending', 'reason' => 'Please review this evaluation.',
        ]);
        $lastDay = $trainee->application->trainingProgram->end_date->copy()->addDays(7);
        $results = $this->race([
            function () use ($lastDay, $supervisor, $request) {
                $this->travelTo($lastDay->copy()->endOfDay());
                auth('api')->setUser($supervisor);
                app(EvaluationService::class)->decide($request->id, ['decision' => 'rejected', 'decision_note' => 'Reviewed']);
            },
            function () use ($lastDay) {
                $this->travelTo($lastDay->copy()->addDay()->startOfDay());
                exit(\Illuminate\Support\Facades\Artisan::call('evaluations:expire-requests'));
            },
        ]);
        $this->assertContains($results, [[0, 0], [0, 2]]);
        $this->assertSame($results === [0, 2] ? 'expired' : 'rejected', $request->fresh()->status->value);
        $this->assertSame('80.00', $evaluation->fresh()->score);
        $request->delete();
        $evaluation->delete();
    }

    private function race(array $operations): array
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires CLI PCNTL to start independent submitters.');
        }

        DB::disconnect();
        $start = microtime(true) + .5;
        $children = [];

        for ($i = 0; $i < count($operations); $i++) {
            $pid = pcntl_fork();
            $this->assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                usleep((int) max(0, ($start - microtime(true)) * 1_000_000));
                try {
                    $operations[$i]();
                    exit(0);
                } catch (AuthorizationException) {
                    exit(2);
                } catch (\Throwable $error) {
                    fwrite(STDERR, $error->getMessage().PHP_EOL);
                    exit(1);
                }
            }
            $children[] = $pid;
        }

        $results = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $results[] = pcntl_wexitstatus($status);
        }
        sort($results);
        return $results;

    }

    private function assignedTrainee(): array
    {
        $supervisor = User::factory()->create();
        $supervisor->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $department = Department::factory()->create(['name' => 'Concurrency fixture '.$supervisor->id]);
        $trainer = Trainer::factory()->create(['user_id' => $supervisor->id, 'department_id' => $department->id]);
        $trainee = Trainee::factory()->create([
            'trainer_id' => $trainer->id, 'department_id' => $department->id,
            'user_id' => User::factory()->create()->id,
            'application_id' => Application::factory()->create([
                'training_program_id' => TrainingProgram::factory()->create([
                    'start_date' => today()->subDays(10), 'end_date' => today()->addDays(2), 'status' => 'Closed',
                ])->id,
            ])->id,
        ]);

        return [$supervisor, $trainee];
    }

    private function payload(): array
    {
        $form = app(EvaluationCatalog::class)->form();

        return [
            'catalog_token' => $form['catalog_token'],
            'answers' => array_map(fn ($criterion) => ['criterion_id' => $criterion['id'], 'rating' => 4], $form['criteria']),
            'potential_for_hiring' => false,
        ];
    }
}

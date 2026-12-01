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
        DB::disconnect();
        $start = microtime(true) + .5;
        $children = [];

        for ($i = 0; $i < 2; $i++) {
            $pid = pcntl_fork();
            $this->assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                usleep((int) max(0, ($start - microtime(true)) * 1_000_000));
                try {
                    app(EvaluationService::class)->create($supervisor, $trainee->id, $payload);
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
        $this->assertSame([0, 2], $results);
        $evaluation = Evaluation::where('trainee_id', $trainee->id)->sole();
        $this->assertSame(7, $evaluation->criteria()->count());
        $this->assertSame('80.00', $evaluation->score);
        $evaluation->delete();
    }

    private function assignedTrainee(): array
    {
        $supervisor = User::factory()->create();
        $supervisor->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->create(['user_id' => $supervisor->id, 'department_id' => $department->id]);
        $trainee = Trainee::factory()->create([
            'trainer_id' => $trainer->id, 'department_id' => $department->id,
            'user_id' => User::factory()->create()->id,
            'application_id' => Application::factory()->create([
                'training_program_id' => TrainingProgram::factory()->create()->id,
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

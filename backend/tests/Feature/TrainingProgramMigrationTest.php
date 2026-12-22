<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Department;
use App\Models\Program;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class TrainingProgramMigrationTest extends TestCase
{
    private const API = '/api/v1/training_program';

    private const FIELDS = [
        'name' => 'Winter Training', 'application_start_date' => '2030-01-10', 'application_end_date' => '2030-01-20',
        'start_date' => '2030-02-01', 'end_date' => '2030-02-28',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // Replay only the migration under test, outside a transaction that MySQL DDL would commit.
        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_duplicate_plan_audit_stops_without_modifying_existing_records(): void
    {
        $migration = require database_path('migrations/2026_12_23_000001_enforce_supervisor_plan_ownership.php');
        $migration->down();
        $trainer = Trainer::factory()->for(User::factory())->for(Department::factory())->create();
        $plan = Program::factory()->for($trainer)->for($trainer->department)->for(TrainingProgram::factory())->create();
        $copy = $plan->replicate();
        $copy->save();
        $before = DB::table('programs')->orderBy('id')->get();

        try {
            $migration->up();
            $this->fail('Duplicate owners must block migration.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString("trainer {$trainer->id}", $e->getMessage());
        }
        $this->assertEquals($before, DB::table('programs')->orderBy('id')->get());
    }

    public function test_migration_classifies_existing_evidence_and_leaves_uncertain_future_programs_protected(): void
    {
        config(['jwt.secret' => str_repeat('test-secret-', 8)]);
        $this->travelTo(Carbon::parse('2030-01-01'));
        $migration = require database_path('migrations/2026_11_18_000004_add_training_program_management.php');
        IsolatedTestDatabase::verify($this->app);
        $migration->down();
        $legacy = fn ($overrides) => DB::table('training_programs')->insertGetId(array_replace(
            self::FIELDS + ['description' => '', 'status' => 'Closed'], $overrides
        ));
        $past = $legacy(['application_start_date' => '2029-12-31']);
        $previouslyOpen = $legacy(['status' => 'Open']);
        $linked = $legacy([]);
        Application::factory()->create(['training_program_id' => $linked]);
        $unknown = $legacy([]);
        $migration->up();
        foreach ([$past, $previouslyOpen, $linked] as $id) {
            $this->assertTrue(TrainingProgram::findOrFail($id)->registration_has_opened);
        }
        $this->assertNull(TrainingProgram::findOrFail($unknown)->registration_has_opened);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $this->deleteJson(self::API.'/'.$unknown, ['expected_revision' => 1])
            ->assertConflict()->assertJsonPath('data.reason', 'unknown_history');
    }

    public function test_lifecycle_upgrade_preserves_ambiguous_archives_and_recovers_known_cutoffs(): void
    {
        $this->travelTo(Carbon::parse('2030-03-10', TrainingProgram::TIMEZONE));
        IsolatedTestDatabase::verify($this->app);
        Schema::table('training_programs', fn ($table) => $table->dropColumn(['drafted_at', 'completed_on']));
        $legacy = fn (array $overrides = []) => DB::table('training_programs')->insertGetId(array_replace(
            self::FIELDS + ['description' => '', 'registration_has_opened' => false], $overrides
        ));
        $archiveDate = '2030-01-01 09:00:00';
        $draft = $legacy(['archived_at' => $archiveDate]);
        $unknownArchive = $legacy(['archived_at' => $archiveDate]);
        $ended = $legacy();
        $extended = $legacy(['end_date' => '2030-03-30', 'registration_has_opened' => true]);
        $audit = static function (int $id, string $action, ?array $before, ?array $after, string $date): void {
            DB::table('training_program_audits')->insert([
                'training_program_id' => $id,
                'actor_id' => 1,
                'action' => $action,
                'before_values' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
                'after_values' => $after ? json_encode($after, JSON_THROW_ON_ERROR) : null,
                'created_at' => $date,
            ]);
        };
        $audit($draft, 'create', null, ['archived_at' => $archiveDate], $archiveDate);
        $audit($extended, 'update', ['archived_at' => null, 'end_date' => '2030-02-28'],
            ['end_date' => '2030-03-30'], '2030-03-01 00:01:00');
        $migration = require database_path('migrations/2026_12_06_100000_add_training_program_lifecycle_state.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('training_programs', ['id' => $draft, 'drafted_at' => $archiveDate, 'archived_at' => null, 'completed_on' => null]);
        $this->assertDatabaseHas('training_programs', ['id' => $unknownArchive, 'drafted_at' => null, 'archived_at' => $archiveDate]);
        foreach ([$ended, $extended] as $id) {
            $this->assertSame('2030-03-01', TrainingProgram::findOrFail($id)->completed_on->toDateString());
        }
        $this->assertDatabaseHas('training_programs', ['id' => $extended, 'end_date' => '2030-03-30']);
    }
}

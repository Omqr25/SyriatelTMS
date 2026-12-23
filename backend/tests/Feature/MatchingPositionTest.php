<?php

namespace Tests\Feature;

use App\Jobs\SyncPositionEmbeddingJob;
use App\Models\AllocationLock;
use App\Models\AllocationRun;
use App\Models\Application;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\MatchingServiceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class MatchingPositionTest extends TestCase
{
    use RefreshDatabase;

    private const EMBED = 'https://matching.test/api/v1/positions/embed';

    private const VECTORS = ['skills' => [1.0, 0.0], 'academic' => [1.0, 0.0], 'practical' => [0.0, 1.0]];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => str_repeat('test-secret-', 8),
            'services.matching.url' => 'https://matching.test',
            'services.matching.api_key' => 'matching-test-key-123',
        ]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_positions_are_hr_only_scoped_to_a_cycle_and_queue_embedding_on_create(): void
    {
        $program = TrainingProgram::factory()->recruiting()->create();
        $other = TrainingProgram::factory()->recruiting()->create();
        $department = Department::factory()->create();
        $url = $this->url($program);
        $fields = [
            'title' => 'Network planning',
            'department_id' => (string) $department->id,
            'required_skills' => ['TCP/IP'],
            'description' => 'Document and plan network improvements.',
            'constraints' => ['allowed_cities' => ['damascus'], 'min_gpa' => '75.5'],
            'min_seats' => 2,
            'max_seats' => 4,
            'embeddings' => self::VECTORS,
        ];

        $this->postJson($url, $fields)->assertUnauthorized();
        $this->login('SUPERVISOR');
        $this->postJson($url, $fields)->assertForbidden();
        $this->getJson($url)->assertForbidden();

        $this->login('HR');
        $id = $this->postJson($url, $fields)->assertCreated()
            ->assertJsonPath('data.department_id', $department->id)
            ->assertJsonPath('data.embedding_status', 'pending')
            ->assertJsonPath('data.constraints.min_gpa', 75.5)
            ->assertJsonMissingPath('data.embeddings')
            ->assertJsonMissingPath('data.embedding_revision')
            ->json('data.id');
        $position = Position::findOrFail($id);
        $this->assertNull($position->embeddings);
        Queue::assertPushedOn('matching', SyncPositionEmbeddingJob::class, fn ($job) => $job->connection === 'matching'
            && $job->afterCommit && $job->positionId === $position->id && $job->revision === $position->embedding_revision);
        Http::assertNothingSent();

        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->url($other))->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson($this->url($other).'/'.$id, ['title' => 'Wrong cycle'])->assertNotFound();
        $this->deleteJson($this->url($other).'/'.$id)->assertNotFound();
        $this->patchJson($url.'/'.$id, ['max_seats' => 1])->assertUnprocessable()->assertJsonValidationErrors('min_seats');
        $this->patchJson($url.'/'.$id, ['constraints' => ['bad_key' => true]])->assertUnprocessable()->assertJsonValidationErrors('constraints');
        $this->patchJson($url.'/'.$id, ['constraints' => ['allowed_cities' => ['invalid']]])->assertUnprocessable()->assertJsonValidationErrors('constraints.allowed_cities.0');
    }

    public function test_an_edit_during_indexing_cannot_publish_stale_vectors(): void
    {
        $position = $this->position();
        $old = new SyncPositionEmbeddingJob($position->id, $position->embedding_revision);

        $calls = 0;
        Http::fake([self::EMBED => function (Request $request) use ($position, &$calls) {
            $this->assertSame((string) $position->id, $request['position_id']);
            $this->assertTrue($request->hasHeader('X-API-Key', 'matching-test-key-123'));
            if ($calls++ === 0) {
                $this->assertSame('Networks', $request['title']);
                $position->update(['title' => 'Updated networks']);
            } else {
                $this->assertSame('Updated networks', $request['title']);
            }

            return Http::response($this->response($position));
        }]);
        $old->handle(app(MatchingServiceClient::class));
        $old->failed(new RuntimeException('Stale job error'));

        $position->refresh();
        $this->assertNull($position->embeddings);
        $this->assertNull($position->embedding_error);
        $this->assertSame('pending', $position->embedding_status);
        $this->assertNotSame($old->revision, $position->embedding_revision);
        Queue::assertPushed(SyncPositionEmbeddingJob::class, 2);

        $new = new SyncPositionEmbeddingJob($position->id, $position->embedding_revision);
        $new->handle(app(MatchingServiceClient::class));
        $position->refresh();
        $this->assertSame('completed', $position->embedding_status);
        $this->assertSame('test-model', $position->embedding_model_version);
        $this->assertEquals(self::VECTORS, $position->allocationPayload()['vectors']);
        $this->assertSame('Updated networks', $position->allocationPayload()['title']);

        $position->update(['max_seats' => 5]);
        $this->assertSame('completed', $position->embedding_status);
        Queue::assertPushed(SyncPositionEmbeddingJob::class, 2);
        $new->handle(app(MatchingServiceClient::class));
        Http::assertSentCount(2);
    }

    public function test_retry_replaces_a_failed_revision_and_archived_positions_are_read_only(): void
    {
        $position = $this->position();
        $job = new SyncPositionEmbeddingJob($position->id, $position->embedding_revision);
        $job->failed(new RuntimeException('Sensitive remote response'));

        $this->login('HR');
        $program = $position->trainingProgram;
        $url = $this->url($program).'/'.$position->id;
        $this->getJson($this->url($program))->assertOk()
            ->assertJsonPath('data.0.embedding_error', 'position_embedding_failed')
            ->assertDontSee('Sensitive remote response');
        $this->postJson($url.'/retry')->assertAccepted()
            ->assertJsonPath('data.embedding_error', null)
            ->assertJsonPath('data.embedding_status', 'pending');
        $this->assertNotSame($job->revision, $position->refresh()->embedding_revision);

        $program->forceFill(['archived_at' => now()])->save();
        $this->getJson($this->url($program))->assertOk();
        $this->patchJson($url, ['title' => 'Change'])->assertConflict();
        $this->postJson($url.'/retry')->assertConflict();
        $this->deleteJson($url)->assertConflict();
    }

    public function test_positions_can_be_prepared_while_matching_is_disabled_and_live_locks_protect_seats(): void
    {
        config(['services.matching.url' => null]);
        $position = $this->position();
        Queue::assertNothingPushed();

        $actor = $this->login('HR');
        $program = $position->trainingProgram;
        $url = $this->url($program).'/'.$position->id;
        $this->postJson($url.'/retry')->assertServiceUnavailable();
        $this->patchJson($url, ['constraints' => ['min_gpa' => 80]])->assertOk()
            ->assertJsonPath('data.constraints.min_gpa', 80);

        foreach (Application::factory()->count(2)->forProgram($program)->create() as $application) {
            AllocationLock::create([
                'program_id' => $program->id,
                'application_id' => $application->id,
                'position_id' => $position->id,
                'locked_by' => $actor->id,
            ]);
        }
        $this->patchJson($url, ['max_seats' => 1])->assertUnprocessable()->assertJsonValidationErrors('max_seats');
        $this->deleteJson($url)->assertConflict();

        AllocationLock::where('position_id', $position->id)->delete();
        $this->deleteJson($url)->assertOk();
        $this->assertModelMissing($position);
    }

    public function test_matching_details_are_required_after_merging_position_edits(): void
    {
        $this->login('HR');
        $position = $this->position();
        $url = $this->url($position->trainingProgram);
        $this->postJson($url, $position->only(['title', 'department_id', 'max_seats']))
            ->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->patchJson("$url/$position->id", ['description' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->patchJson("$url/$position->id", ['description' => null, 'required_skills' => ['TCP/IP']])
            ->assertOk();
    }

    public function test_all_zero_vectors_cannot_complete_position_indexing(): void
    {
        $position = $this->position();
        $response = $this->response($position);
        $response['vectors'] = array_fill_keys(array_keys(self::VECTORS), [0, 0]);
        Http::fake([self::EMBED => Http::response($response)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invalid position embedding');
        (new SyncPositionEmbeddingJob($position->id, $position->embedding_revision))
            ->handle(app(MatchingServiceClient::class));
    }

    public function test_upgrade_flags_only_completed_positions_with_empty_vectors(): void
    {
        $empty = $this->position();
        $ready = $this->position();
        $pending = $this->position();
        $empty->forceFill(['embedding_status' => 'completed', 'embeddings' => array_fill_keys(array_keys(self::VECTORS), [0, 0])])->save();
        $ready->forceFill(['embedding_status' => 'completed', 'embeddings' => self::VECTORS])->save();

        $migration = require database_path('migrations/2026_12_17_000001_flag_empty_position_embeddings.php');
        $migration->up();

        $this->assertSame('failed', $empty->refresh()->embedding_status);
        $this->assertSame('completed', $ready->refresh()->embedding_status);
        $this->assertSame('pending', $pending->refresh()->embedding_status);
    }

    private const DEFINITIONS = '/api/v1/position-definitions';

    private function definition(): array
    {
        return $this->postJson(self::DEFINITIONS, [
            'department_id' => Department::factory()->create()->id, 'title' => 'Networks',
            'description' => 'Plan network upgrades.', 'constraints' => ['min_gpa' => 80],
            'required_skills' => ['TCP/IP'], 'min_seats' => 1, 'max_seats' => 4,
        ])->assertCreated()->json('data');
    }

    public function test_department_catalog_permissions_validation_revisions_and_archiving(): void
    {
        $this->login('SUPERVISOR');
        $this->getJson(self::DEFINITIONS)->assertForbidden();
        $this->postJson(self::DEFINITIONS)->assertForbidden();
        $hr = $this->login('HR');
        $this->postJson('/api/v1/department', ['name' => 'IT', 'location' => 'Damascus', 'description' => 'Engineering'])
            ->assertOk()->assertJsonPath('data.description', 'Engineering');
        $this->patchJson(self::DEFINITIONS.'/0', ['title' => 'Invalid'])->assertNotFound();
        $row = $this->definition();
        $this->assertSame($hr->id, $row['created_by']);
        $path = self::DEFINITIONS.'/'.$row['id'];
        $this->putJson('/api/v1/department/'.$row['department_id'], ['description' => 'Technical'])
            ->assertOk()->assertJsonPath('data.description', 'Technical');
        $this->getJson(self::DEFINITIONS.'?department_id='.Department::factory()->create()->id)->assertJsonCount(0, 'data');
        $this->patchJson($path, ['expected_revision' => 1, 'max_seats' => 0])->assertUnprocessable();
        $this->patchJson($path, ['expected_revision' => 1, 'min_seats' => 5])->assertUnprocessable();
        $this->patchJson($path, ['expected_revision' => 1, 'title' => 'Planning'])->assertOk()->assertJsonPath('data.revision', 2);
        $this->patchJson($path, ['expected_revision' => 1, 'title' => 'Old'])->assertConflict();
        $this->postJson("$path/archive", ['expected_revision' => 2])->assertOk();
        $this->getJson(self::DEFINITIONS)->assertJsonCount(0, 'data');
        $this->getJson(self::DEFINITIONS.'?department_id='.$row['department_id'])->assertJsonPath('data.0.title', 'Planning');
        $this->patchJson($path, ['expected_revision' => 3, 'title' => 'Again'])->assertConflict();
        Queue::assertNothingPushed();
    }

    public function test_snapshots_sync_only_after_fresh_confirmation_and_preserve_legacy_positions(): void
    {
        $this->login('HR');
        $legacy = $this->position();
        $url = $this->url($legacy->trainingProgram);
        $row = $this->definition();
        $path = self::DEFINITIONS.'/'.$row['id'];
        $snapshot = $legacy->trainingProgram->positions()->where('position_definition_id', $row['id'])->sole();
        $id = $snapshot->id;
        $this->assertSame(4, $snapshot->inherited_max_seats);
        $this->assertSame(80.0, $snapshot->matchingConstraints()['min_gpa']);
        $other = TrainingProgram::factory()->recruiting()->create();
        $secondId = $other->positions()->sole()->id;
        $this->getJson($this->url($other)."/$id/sync")->assertNotFound();
        $other->forceFill(['completed_on' => today()])->save();
        $historical = Position::findOrFail($secondId)->getRawOriginal();
        $this->deleteJson("$url/$id")->assertConflict();
        $this->patchJson("$url/$id", ['max_seats' => 6, 'constraints' => ['min_gpa' => 70]])->assertOk();
        $this->patchJson($path, ['expected_revision' => 1, 'title' => 'New'])->assertOk();
        $this->assertSame('Networks', Position::find($id)->title);
        $sync = "$url/$id/sync";
        $token = $this->getJson($sync)->assertOk()->assertJsonPath('data.changes.min_gpa.before', 70)
            ->assertJsonPath('data.changes.max_seats.after', 4)->json('data.confirmation');
        $this->patchJson($path, ['expected_revision' => 2, 'title' => 'Latest'])->assertOk();
        $this->postJson($sync, ['confirmation' => $token])->assertConflict();
        $token = $this->getJson($sync)->json('data.confirmation');
        $this->patchJson("$url/$id", ['max_seats' => 7])->assertOk();
        $this->postJson($sync, ['confirmation' => $token])->assertConflict();
        $token = $this->getJson($sync)->json('data.confirmation');
        $this->postJson($sync, ['confirmation' => $token])->assertOk()->assertJsonPath('data.title', 'Latest')
            ->assertJsonPath('data.definition_revision', 3)->assertJsonPath('data.max_seats', 4);
        $this->postJson("$path/archive", ['expected_revision' => 3])->assertOk();
        $this->getJson($sync)->assertConflict();
        $this->assertSame('Latest', Position::find($id)->title);
        $this->assertSame($historical, Position::findOrFail($secondId)->getRawOriginal());
        $this->assertNull($legacy->refresh()->position_definition_id);
        $this->assertSame('Networks', $legacy->title);
    }

    public function test_capacity_sync_keeps_vectors_and_disabled_positions_are_excluded_from_allocation(): void
    {
        $actor = $this->login('HR');
        $program = TrainingProgram::factory()->recruiting()->create();
        $url = $this->url($program);
        $row = $this->definition();
        $path = self::DEFINITIONS.'/'.$row['id'];
        $id = $program->positions()->sole()->id;
        $pos = Position::findOrFail($id);
        $pos->forceFill(['embedding_status' => 'completed', 'embeddings' => self::VECTORS])->save();
        $this->patchJson($path, ['expected_revision' => 1, 'max_seats' => 2])->assertOk();
        $sync = "$url/$id/sync";
        $this->postJson($sync, ['confirmation' => $this->getJson($sync)->json('data.confirmation')])
            ->assertOk()->assertJsonPath('data.embedding_status', 'completed');
        $this->patchJson("$url/$id", ['enabled' => false])->assertOk();
        $this->getJson(str_replace('/positions', '/runs', $url))->assertJsonPath('data.readiness.positions.total', 0);
        $app = Application::factory()->forProgram($program)->create();
        $this->putJson(str_replace('/positions', '/locks/'.$app->id, $url), ['position_id' => $id])->assertNotFound();
        $this->patchJson("$url/$id", ['enabled' => true])->assertOk();
        Queue::assertPushed(SyncPositionEmbeddingJob::class, 1);
        AllocationLock::create(['program_id' => $program->id, 'application_id' => $app->id, 'position_id' => $id, 'locked_by' => $actor->id]);
        $this->patchJson("$url/$id", ['enabled' => false])->assertConflict();
        $this->patchJson($path, ['expected_revision' => 2, 'title' => 'New'])->assertOk();
        $this->postJson($sync, ['confirmation' => $this->getJson($sync)->json('data.confirmation')])->assertConflict();
        $program->forceFill(['completed_on' => today()])->save();
        $this->getJson($sync)->assertConflict();
        $this->patchJson("$url/$id", ['max_seats' => 4])->assertConflict();
        $this->assertSame(2, $pos->refresh()->max_seats);
    }

    public function test_population_only_fills_gaps_and_keeps_overrides_and_history(): void
    {
        $this->login('HR');
        $done = TrainingProgram::factory()->recruiting()->create(['completed_on' => today()]);
        $archived = TrainingProgram::factory()->recruiting()->create(['archived_at' => now()]);
        $ended = TrainingProgram::factory()->recruiting()->create(['end_date' => today()->subDay()]);
        $row = $this->definition();
        $live = TrainingProgram::factory()->recruiting()->create(['start_date' => today()->subDay()]);
        $first = $live->positions()->sole();
        $this->patchJson($this->url($live)."/$first->id", [
            'enabled' => false, 'max_seats' => 7, 'title' => 'Local',
        ])->assertOk();
        $second = $this->definition();
        $this->artisan('matching:populate-positions')->assertSuccessful();
        $this->assertSame(2, $live->positions()->count());
        $this->assertTrue($live->positions()->where('position_definition_id', $second['id'])->sole()->enabled);
        $this->assertFalse($first->refresh()->enabled);
        $this->assertSame('Local', $first->title);
        $this->assertSame(7, $first->max_seats);
        foreach ([$done, $ended, $archived] as $program) {
            $this->assertFalse($program->positions()->exists());
        }
        $this->postJson(self::DEFINITIONS.'/'.$row['id'].'/archive', ['expected_revision' => 1])->assertOk();
        $new = TrainingProgram::factory()->recruiting()->create();
        $this->assertSame($second['id'], $new->positions()->sole()->position_definition_id);
    }

    public function test_population_waits_for_current_allocation_and_recovers_on_reconciliation(): void
    {
        $actor = $this->login('HR');
        $program = TrainingProgram::factory()->recruiting()->create();
        $run = AllocationRun::create([
            'program_id' => $program->id, 'status' => 'running', 'created_by' => $actor->id,
            'weights_version' => AllocationRun::WEIGHTS_VERSION,
            'scoring_configuration' => AllocationRun::SCORING_CONFIGURATION,
        ]);
        $row = $this->definition();
        $this->assertFalse($program->positions()->exists());
        $run->update(['status' => 'completed']);
        $this->artisan('matching:populate-positions')->assertSuccessful();
        $this->assertSame($row['id'], $program->positions()->sole()->position_definition_id);
    }

    private function position(): Position
    {
        return TrainingProgram::factory()->recruiting()->create()->positions()->create([
            'title' => 'Networks',
            'description' => 'Plan network upgrades.',
            'department_id' => Department::factory()->create()->id,
            'max_seats' => 3,
        ]);
    }

    private function response(Position $position): array
    {
        return ['position_id' => (string) $position->id, 'vectors' => self::VECTORS, 'model_version' => 'test-model'];
    }

    private function url(TrainingProgram $program): string
    {
        return '/api/v1/training-programs/'.$program->id.'/matching/positions';
    }

    private function login(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => $role]));
        $this->actingAs($user, 'api');

        return $user;
    }
}

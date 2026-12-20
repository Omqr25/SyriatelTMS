<?php

namespace Tests\Feature;

use App\Jobs\SyncPositionEmbeddingJob;
use App\Models\AllocationLock;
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

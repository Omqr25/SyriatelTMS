<?php

namespace Tests\Feature;

use App\Models\AllocationLock;
use App\Models\Application;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\MatchingReviewFixtures;
use Tests\TestCase;

final class EnrollmentPlacementTest extends TestCase
{
    use MatchingReviewFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertSuccessful();
        $this->fixtures();
        config(['app.frontend_url' => 'https://portal.example.test', 'services.matching.url' => null]);
        Role::firstOrCreate(['role' => 'TRAINEE']);
    }

    private function accepted(): string
    {
        $trainer = Trainer::factory()->forUser(User::factory()->create())
            ->forDepartment($this->position->department)->create();
        $applicant = Application::factory()->forProgram($this->program)->create(['status' => 'accepted']);
        $applicant->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);

        return "/api/v1/application/$applicant->id";
    }

    public function test_activation_and_association_are_independent_of_capacity_and_matching(): void
    {
        $seat = $this->accepted();
        $this->postJson("$seat/activate", ['reserved_position_id' => $this->position->id])->assertOk();
        $this->getJson("$seat/placement")->assertJsonPath('data.position_id', null)->assertJsonPath('data.positions.0.remaining', 0);
        $plain = $this->accepted();
        $this->postJson("$plain/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->getJson("$plain/placement")->assertJsonPath('data.version', 0);
        $associated = $this->accepted();
        $this->postJson("$associated/activate", ['position_id' => $this->position->id])->assertOk();
        $this->getJson("$associated/placement")->assertJsonPath('data.position_id', $this->position->id)
            ->assertJsonPath('data.reserved_position_id', null);
        $this->assertDatabaseCount('enrollment_placements', 2);
    }

    public function test_capacity_edits_keep_room_for_locks_after_reservations(): void
    {
        $this->position->update(['description' => 'Networking', 'max_seats' => 3]);
        $this->postJson($this->accepted().'/activate', ['reserved_position_id' => $this->position->id])->assertOk();
        AllocationLock::create([
            'program_id' => $this->program->id, 'application_id' => $this->applicant->id,
            'position_id' => $this->position->id, 'locked_by' => $this->hr->id,
        ]);
        $path = "$this->url/positions/{$this->position->id}";
        $this->patchJson($path, ['max_seats' => 1])->assertUnprocessable();
        $this->assertSame(3, $this->position->refresh()->max_seats);
        $this->patchJson($path, ['max_seats' => 2])->assertOk();
        $next = $this->accepted();
        $this->getJson("$next/placement")->assertJsonPath('data.positions.0.remaining', 0);
        $this->postJson("$next/activate", ['reserved_position_id' => $this->position->id])->assertConflict();
        $this->postJson("$next/activate", ['position_id' => $this->position->id])->assertOk();
        $this->putJson("$next/placement", ['position_id' => null, 'reserved_position_id' => $this->position->id, 'version' => 1])->assertConflict();
        $this->assertDatabaseHas('allocation_locks', ['position_id' => $this->position->id]);
        $this->assertDatabaseHas('enrollment_placements', ['reserved_position_id' => $this->position->id]);
    }

    public function test_replay_release_conflicts_authorization_and_history(): void
    {
        $first = $this->accepted();
        $second = $this->accepted();
        $both = ['position_id' => $this->position->id, 'reserved_position_id' => $this->position->id];
        $this->postJson("$first/activate", $both)->assertOk();
        $this->postJson("$second/activate", $both)->assertConflict();
        $this->assertDatabaseCount('trainees', 1);
        $this->putJson("$first/placement", $both + ['version' => 0])->assertOk();
        $this->assertDatabaseCount('enrollment_placements', 1);
        $release = ['version' => 1, 'reserved_position_id' => null] + $both;
        $this->putJson("$first/placement", $release)->assertOk()->assertJsonPath('data.version', 2);
        $this->putJson("$first/placement", $both + ['version' => 1])->assertConflict();
        $this->postJson("$second/activate", $both)->assertOk();
        $this->assertDatabaseCount('enrollment_placements', 3);
        $this->assertDatabaseHas('enrollment_placements', ['version' => 1] + $both);
        $other = TrainingProgram::factory()->recruiting()->create();
        $foreign = $other->positions()->create(['department_id' => $this->position->department_id, 'title' => 'Other', 'max_seats' => 1]);
        $this->putJson("$first/placement", ['version' => 2, 'position_id' => $foreign->id] + $release)->assertConflict();
        $this->actingAs($this->reviewer('SUPERVISOR'), 'api')->putJson("$second/placement", $release)->assertForbidden();
        $this->program->forceFill(['archived_at' => now()])->save();
        $this->actingAs($this->hr, 'api')->putJson("$second/placement", $release)->assertConflict();
    }

    #[Group('mysql')]
    public function test_two_activations_competing_for_the_last_seat(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires isolated MySQL and PCNTL.');
        }
        $first = $this->accepted();
        $second = $this->accepted();
        $seat = ['reserved_position_id' => $this->position->id];
        DB::disconnect();
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($parent);
            stream_set_timeout($child, 15);
            if (fgets($child) !== "go\n") {
                exit(1);
            }
            DB::connection()->beforeExecuting(function ($sql) use ($child) {
                if (str_contains($sql, 'training_programs') && str_contains($sql, 'for update')) {
                    fwrite($child, "locking\n");
                }
            });
            exit($this->postJson("$second/activate", $seat)->status() === 409 ? 0 : 2);
        }
        $this->assertGreaterThan(0, $pid);
        fclose($child);
        stream_set_timeout($parent, 15);
        try {
            DB::transaction(function () use ($first, $seat, $parent) {
                $this->postJson("$first/activate", $seat)->assertOk();
                fwrite($parent, "go\n");
                $this->assertSame("locking\n", fgets($parent));
                $read = [$parent];
                $write = $except = null;
                $this->assertSame(0, stream_select($read, $write, $except, 0, 250000));
            });
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame(1, DB::table('enrollment_placements')->where($seat)->count());
    }
}

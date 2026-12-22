<?php

namespace Tests\Feature;

use App\Exceptions\ErrorException;
use App\Models\{Department, Program, Role, Trainer, TrainingProgram, User};
use App\Services\Task\ProgramService;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

final class TrainingPlanConcurrencyTest extends TestCase
{
    public function test_two_simultaneous_creates_commit_one_plan_and_one_phase(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires isolated MySQL and CLI PCNTL.');
        }
        IsolatedTestDatabase::verify($this->app);
        // Forked connections need committed fixtures, outside RefreshDatabase transactions.
        RefreshDatabaseState::$migrated = false;
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        $trainer = Trainer::factory()->for($user)->for(Department::factory())->create();
        $cycle = TrainingProgram::factory()->create([
            'status' => 'Closed', 'application_start_date' => today()->subDays(20),
            'application_end_date' => today()->subDays(5), 'start_date' => today()->subDay(),
            'end_date' => today()->addDays(12),
        ]);
        request()->headers->set('X-Training-Program', (string) $cycle->id);
        $create = function () use ($user) {
            try {
                app(ProgramService::class)->store($user, [
                    'title' => 'Plan', 'description' => 'Training',
                    'phases' => [['name' => 'First', 'description' => 'Exercise']],
                ]);
                return 200;
            } catch (ErrorException $e) {
                return $e->errorCode;
            }
        };

        DB::disconnect();
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($parent);
            fread($child, 1);
            fwrite($child, (string) $create());
            fclose($child);
            exit(0);
        }
        $this->assertGreaterThan(0, $pid);
        fclose($child);
        fwrite($parent, '1');
        $results = [$create(), (int) stream_get_contents($parent)];
        fclose($parent);
        pcntl_waitpid($pid, $status);
        $this->assertEqualsCanonicalizing([200, 409], $results);
        $plan = Program::where('training_program_id', $cycle->id)->where('trainer_id', $trainer->id)->sole();
        $this->assertCount(1, $plan->milestones);
    }
}

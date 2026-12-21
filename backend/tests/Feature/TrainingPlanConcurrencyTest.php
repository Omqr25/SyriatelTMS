<?php

namespace Tests\Feature;

use App\Models\{Department, Role, Trainer, TrainingProgram, User};
use App\Services\Task\ProgramService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class TrainingPlanConcurrencyTest extends TestCase
{
    public static function writers(): array
    {
        return ['creates' => [false, false], 'mixed' => [false, true], 'edits' => [true, true]];
    }

    #[DataProvider('writers')]
    public function test_second_writer_rechecks_dates_after_first_commits(bool $editFirst, bool $editSecond): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires isolated MySQL and CLI PCNTL.');
        }
        IsolatedTestDatabase::verify($this->app);
        $this->artisan('migrate')->assertSuccessful();
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'SUPERVISOR']));
        Trainer::factory()->create(['user_id' => $user->id, 'department_id' => Department::factory()->create()->id]);
        $cycle = TrainingProgram::factory()->create([
            'status' => 'Closed', 'start_date' => today()->subDay(), 'end_date' => today()->addDays(30),
        ]);
        $this->actingAs($user, 'api');
        request()->headers->set('X-Training-Program', (string) $cycle->id);
        $service = app(ProgramService::class);
        $create = fn ($start, $end) => $service->store($user, [
            'title' => 'Training', 'description' => 'Test', 'phases' => [],
            'start_date' => today()->addDays($start)->toDateString(),
            'deadline' => today()->addDays($end)->toDateString(),
        ]);
        $first = $editFirst ? $create(2, 4) : null;
        $second = $editSecond ? $create(9, 11) : null;
        $shared = today()->addDays(7)->toDateString();

        DB::disconnect();
        [$parent, $worker] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);
        if (! $pid) {
            fclose($parent);
            stream_set_timeout($worker, 10);
            if (fgets($worker) !== "start\n") {
                exit(1);
            }
            DB::connection()->beforeExecuting(static function ($sql) use ($worker) {
                if (str_contains($sql, 'training_programs') && str_contains($sql, 'for update')) {
                    fwrite($worker, "locking\n");
                }
            });
            try {
                $second ? $service->update($second->id, ['start_date' => $shared]) : $create(7, 11);
                exit(2);
            } catch (ValidationException $e) {
                exit(($e->errors()['start_date'][0] ?? null) === __('plan_validation.overlap') ? 0 : 3);
            }
        }
        fclose($worker);
        stream_set_timeout($parent, 10);
        DB::transaction(function () use ($first, $service, $shared, $create, $parent) {
            $first ? $service->update($first->id, ['deadline' => $shared]) : $create(2, 7);
            fwrite($parent, "start\n");
            $this->assertSame("locking\n", fgets($parent));
        });
        fclose($parent);
        pcntl_waitpid($pid, $status);
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame(1, $cycle->programs()->where('start_date', '<=', $shared)->where('deadline', '>=', $shared)->count());
    }
}

<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\Department;
use App\Models\Interview;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class InterviewMySqlConcurrencyTest extends TestCase
{
    public function test_two_overlapping_bookings_for_one_supervisor_only_commit_once(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires a disposable MySQL test database.');
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $hr = User::factory()->create();
        $trainer = Trainer::factory()->create([
            'user_id' => User::factory()->create()->id, 'department_id' => Department::factory()->create()->id,
        ]);
        $program = TrainingProgram::factory()->create();
        $applications = Application::factory()->forProgram($program)->count(2)->create(['status' => ApplicationStatus::QUALIFIED]);
        foreach ($applications as $application) {
            $application->assigns()->create(['trainer_id' => $trainer->id, 'status' => 'assigned']);
        }

        $monday = now('Asia/Damascus')->next('Monday')->toDateString();
        $workers = [
            $this->worker($hr, $trainer, $applications[0], "$monday 10:00", 45),
            $this->worker($hr, $trainer, $applications[1], "$monday 10:30", 30),
        ];
        DB::beginTransaction();
        try {
            Trainer::lockForUpdate()->findOrFail($trainer->id);
            foreach ($workers as $worker) {
                $worker->start();
            }

            $deadline = microtime(true) + 10;
            do {
                $waiting = (int) DB::scalar(
                    'SELECT COUNT(*) FROM information_schema.processlist
                     WHERE db = DATABASE() AND id <> CONNECTION_ID() AND info LIKE ? AND info LIKE ?',
                    ['%trainers%', '%for update%'],
                );
                if ($waiting === count($workers)) {
                    break;
                }
                usleep(25_000);
            } while (microtime(true) < $deadline);
            $this->assertSame(2, $waiting, 'Both bookings must reach the supervisor row lock.');
            DB::commit();

            $codes = [];
            foreach ($workers as $worker) {
                $codes[] = $worker->wait();
                $this->assertSame('', $worker->getErrorOutput());
            }
            sort($codes);
            $this->assertSame([0, 2], $codes);
            $this->assertSame(1, Interview::where('trainer_id', $trainer->id)->count());
            $this->assertSame(1, Application::whereKey($applications->modelKeys())->where('status', ApplicationStatus::FOR_INTERVIEW)->count());
            $this->assertSame(1, Application::whereKey($applications->modelKeys())->where('status', ApplicationStatus::QUALIFIED)->count());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }

    private function worker(User $hr, Trainer $trainer, Application $application, string $time, int $duration): Process
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Tests\Support\IsolatedTestDatabase::verify($app);
            Illuminate\Support\Facades\Queue::fake();
            auth('api')->setUser(App\Models\User::findOrFail($argv[1]));
            try {
                app(App\Services\Training\ApplicationService::class)->scheduleInterview((int) $argv[3], [
                    'trainer_id' => (int) $argv[2], 'time' => $argv[4], 'duration_minutes' => (int) $argv[5], 'location' => 'HQ',
                ]);
            } catch (App\Exceptions\ErrorException $exception) {
                if (($exception->data['reason'] ?? null) === 'interview_conflict') exit(2);
                throw $exception;
            }
            PHP;

        return new Process([
            PHP_BINARY, '-r', $code, (string) $hr->id, (string) $trainer->id, (string) $application->id, $time, (string) $duration,
        ], base_path(), timeout: 20);
    }
}

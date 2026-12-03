<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\TraineeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Department;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class TrainingCompletionMySqlConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires a disposable MySQL test database to verify concurrent completion.');
        }

        IsolatedTestDatabase::verify($this->app);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    public function test_two_waiting_completion_jobs_revoke_credentials_exactly_once(): void
    {
        $today = today('Asia/Damascus');
        $program = TrainingProgram::factory()->create([
            'application_start_date' => $today->copy()->subDays(30),
            'application_end_date' => $today->copy()->subDays(20),
            'start_date' => $today->copy()->subDays(19),
            'end_date' => $today->copy()->subDay(),
        ]);
        $account = User::factory()->create();
        $account->roles()->attach(Role::firstOrCreate(['role' => UserRole::TRAINEE->value]));
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->create(['user_id' => User::factory()->create()->id, 'department_id' => $department->id]);
        $application = $program->applications()->save(
            Application::factory()->make(['status' => ApplicationStatus::ACTIVE]),
        );
        $trainee = $application->trainee()->create([
            'user_id' => $account->id,
            'department_id' => $department->id,
            'trainer_id' => $trainer->id,
            'status' => TraineeStatus::ACTIVE,
        ]);
        $account->deviceTokens()->create(['token' => 'completion-fixture-'.$account->id, 'platform' => 'web']);
        $resetToken = Password::createToken($account);
        $sessionVersion = $account->fresh()->session_version;

        $workers = [];
        DB::beginTransaction();
        try {
            TrainingProgram::lockForUpdate()->findOrFail($program->id);
            $workers = [$this->completionWorker($program), $this->completionWorker($program)];
            foreach ($workers as $worker) {
                $worker->start();
            }

            $deadline = microtime(true) + 10;
            do {
                foreach ($workers as $worker) {
                    $this->assertTrue($worker->isRunning(), $worker->getErrorOutput().$worker->getOutput());
                }

                $waiting = (int) DB::scalar(
                    'SELECT COUNT(*) FROM information_schema.processlist
                     WHERE db = DATABASE() AND id <> CONNECTION_ID() AND info LIKE ? AND info LIKE ?',
                    ['%training_programs%', '%for update%'],
                );
                if ($waiting === count($workers)) {
                    break;
                }
                usleep(25_000);
            } while (microtime(true) < $deadline);

            $this->assertSame(count($workers), $waiting, 'Both jobs must reach the locked program row.');
            DB::commit();

            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }

        $this->assertSame(ApplicationStatus::COMPLETED, $application->fresh()->status);
        $this->assertSame(TraineeStatus::COMPLETED, $trainee->fresh()->status);
        $this->assertSame(UserStatus::INACTIVE, $account->fresh()->status);
        $this->assertSame($sessionVersion + 1, $account->fresh()->session_version);
        $this->assertSame(0, $account->deviceTokens()->count());
        $this->assertFalse(Password::tokenExists($account, $resetToken));
    }

    private function completionWorker(TrainingProgram $program): Process
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Tests\Support\IsolatedTestDatabase::verify($app);
            $program = App\Models\TrainingProgram::findOrFail($argv[1]);
            $app->call([new App\Jobs\CompleteTraineesJob($program), 'handle']);
            PHP;

        return new Process([PHP_BINARY, '-r', $code, (string) $program->id], base_path(), timeout: 20);
    }
}

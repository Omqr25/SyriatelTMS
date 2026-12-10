<?php

namespace Tests\Feature;

use App\Enums\CertificateState;
use App\Enums\FormQuestionType;
use App\Enums\SurveyStatus;
use App\Enums\UserStatus;
use App\Exceptions\ProgramLifecycleConflict;
use App\Models\Certificate;
use App\Models\Survey;
use App\Models\Trainee;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Certificate\CertificateDispatch;
use App\Services\Surveys\SurveyLifecycle;
use App\Services\Training\TrainingProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CertificateFixtures;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;
use Throwable;

final class TrainingProgramArchiveConcurrencyTest extends TestCase
{
    use CertificateFixtures {
        member as private certificateFixtureMember;
    }

    public function test_archive_serializes_with_certificate_retry_and_survey_publish(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires explicitly isolated MySQL and CLI PCNTL.');
        }
        IsolatedTestDatabase::verify($this->app);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', TrainingProgram::TIMEZONE));
        $hr = $this->member('HR');

        $certificateProgram = $this->completedProgram();
        $failed = Certificate::factory()->create([
            'training_program_id' => $certificateProgram->id,
            'trainee_id' => $this->completedTrainee($certificateProgram)->id,
            'state' => CertificateState::Failed,
        ]);
        $this->assertArchiveWins($certificateProgram, $hr,
            fn () => app(CertificateDispatch::class)->retry($hr, $certificateProgram->id, $failed->id));
        $this->assertSame(CertificateState::Failed, $failed->fresh()->state);

        $surveyProgram = $this->completedProgram();
        $this->completedTrainee($surveyProgram);
        $survey = Survey::create([
            'training_program_id' => $surveyProgram->id,
            'created_by' => $hr->id,
            'title' => 'Training feedback',
            'include_completed_trainees' => true,
        ]);
        $survey->questions()->create([
            'prompt' => 'How can we improve?',
            'type' => FormQuestionType::Text,
            'display_order' => 1,
        ]);
        $this->assertArchiveWins($surveyProgram, $hr, fn () => app(SurveyLifecycle::class)->publish($survey->id, [
            'expected_revision' => $survey->revision,
            'start_mode' => 'now',
        ]));
        $this->assertSame(SurveyStatus::DRAFT, $survey->fresh()->status);
    }

    private function completedProgram(): TrainingProgram
    {
        $program = $this->program();
        $program->forceFill(['completed_on' => '2026-12-01'])->save();

        return $program;
    }

    private function member(string $role, array $attributes = []): User
    {
        return $this->certificateFixtureMember($role, $attributes + ['email' => Str::uuid().'@example.test']);
    }

    private function completedTrainee(TrainingProgram $program): Trainee
    {
        $trainee = $this->trainee($program, ['status' => 'completed']);
        $trainee->user->forceFill([
            'status' => UserStatus::INACTIVE,
            'training_completion_program_id' => $program->id,
        ])->save();

        return $trainee;
    }

    private function assertArchiveWins(TrainingProgram $program, User $hr, callable $competingWrite): void
    {
        DB::disconnect();
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        [$parent, $worker] = $sockets;
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);

        if ($pid === 0) {
            fclose($parent);
            stream_set_timeout($worker, 10);
            if (fgets($worker) !== "start\n") {
                exit(1);
            }
            DB::connection()->beforeExecuting(static function (string $sql) use ($worker) {
                if (preg_match('/\x60training_programs\x60.*(?:for update|lock in share mode)$/i', $sql)) {
                    fwrite($worker, "locking\n");
                }
            });
            try {
                $competingWrite();
                exit(2);
            } catch (ProgramLifecycleConflict $exception) {
                exit($exception->reasonCode === 'PROGRAM_ARCHIVED' ? 0 : 3);
            } catch (Throwable $exception) {
                fwrite(STDERR, $exception->getMessage().PHP_EOL);
                exit(4);
            }
        }

        fclose($worker);
        stream_set_timeout($parent, 10);
        try {
            DB::transaction(function () use ($parent, $program, $hr) {
                app(TrainingProgramService::class)->setArchived($program->id, true, $hr, $program->revision);
                // The competing writer reaches the lock while archive still owns the row.
                fwrite($parent, "start\n");
                $this->assertSame("locking\n", fgets($parent));
            });
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertNotNull($program->fresh()->archived_at);
    }
}

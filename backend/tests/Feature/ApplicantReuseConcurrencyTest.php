<?php

namespace Tests\Feature;

use App\Exceptions\ErrorException;
use App\Models\Application;
use App\Models\ApplicationReassignment;
use App\Models\Role;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Training\ApplicantReuse;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class ApplicantReuseConcurrencyTest extends TestCase
{
    public function test_two_destinations_cannot_both_claim_one_identity(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires isolated MySQL and CLI PCNTL.');
        }
        IsolatedTestDatabase::verify($this->app);
        $this->artisan('migrate')->assertSuccessful();
        config(['jwt.secret' => str_repeat('test-secret-', 8), 'services.matching.url' => null]);
        $hr = User::factory()->create();
        $hr->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $this->actingAs($hr, 'api');
        $past = TrainingProgram::factory()->create(['end_date' => today()->subDay()]);
        $source = Application::factory()->forProgram($past)->create([
            'status' => 'pending', 'birth_date' => today()->subYears(25),
        ]);
        [$one, $two] = TrainingProgram::factory()->count(2)->create([
            'application_start_date' => today(), 'application_end_date' => today()->addDays(6),
            'start_date' => today()->addDays(7), 'end_date' => today()->addDays(60),
        ]);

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
                if (str_contains($sql, 'applicant_identities') && str_contains($sql, 'for update')) {
                    fwrite($worker, "locking\n");
                }
            });
            try {
                app(ApplicantReuse::class)->create($source->id, $two->id);
                exit(2);
            } catch (ErrorException $error) {
                exit($error->errorCode === 409 ? 0 : 3);
            }
        }
        fclose($worker);
        stream_set_timeout($parent, 10);
        try {
            DB::transaction(function () use ($parent, $source, $one) {
                app(ApplicantReuse::class)->create($source->id, $one->id);
                fwrite($parent, "start\n");
                $this->assertSame("locking\n", fgets($parent));
            });
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame(1, ApplicationReassignment::where('source_application_id', $source->id)->count());
        $this->assertSame(2, $source->applicantIdentity->applications()->count());
    }
}

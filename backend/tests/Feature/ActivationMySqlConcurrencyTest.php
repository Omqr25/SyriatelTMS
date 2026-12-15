<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class ActivationMySqlConcurrencyTest extends TestCase
{
    public function test_two_simultaneous_submissions_consume_one_invitation_once(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires a migrated, isolated MySQL database with row locking.');
        }
        $user = User::factory()->create(['password' => null, 'must_change_password' => true]);
        $token = Password::createToken($user);
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Tests\Support\IsolatedTestDatabase::verify($app);
            $request = Illuminate\Http\Request::create('/api/v1/auth/reset-password', 'POST',
                json_decode(stream_get_contents(STDIN), true), [], [], ['HTTP_ACCEPT' => 'application/json']);
            $request->headers->set('X-Request-Timestamp', (string) now()->timestamp);
            $request->headers->set('X-Request-Nonce', bin2hex(random_bytes(16)));
            echo $kernel->handle($request)->getStatusCode();
            PHP;

        $workers = [];
        DB::beginTransaction();
        try {
            User::lockForUpdate()->findOrFail($user->id);
            foreach (['Chosen-password2-one', 'Chosen-password2-two'] as $password) {
                $worker = new Process([PHP_BINARY, '-r', $code], base_path(), timeout: 20);
                $worker->setInput(json_encode(['email' => $user->email, 'token' => $token,
                    'password' => $password, 'password_confirmation' => $password]));
                $worker->start();
                $workers[$password] = $worker;
            }
            $deadline = microtime(true) + 10;
            do {
                usleep(25000);
                $waiting = DB::scalar('SELECT COUNT(*) FROM information_schema.processlist
                    WHERE db = DATABASE() AND id <> CONNECTION_ID() AND info LIKE ? AND info LIKE ?',
                    ['%users%', '%for update%']);
            } while ($waiting < 2 && microtime(true) < $deadline);
            $this->assertSame(2, (int) $waiting);
            DB::commit();
            $statuses = [];
            foreach ($workers as $password => $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $statuses[$password] = $worker->getOutput();
            }
            $this->assertEqualsCanonicalizing(['200', '410'], array_values($statuses));
            $this->assertTrue(Hash::check(array_search('200', $statuses, true), $user->fresh()->password));
            $this->assertSame(1, $user->fresh()->session_version);
            $this->assertFalse(Password::tokenExists($user, $token));
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }
}

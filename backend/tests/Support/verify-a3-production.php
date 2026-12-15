<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Artisan, Auth, DB, Password};

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! $app->environment('production') || $app->configurationIsCached()
    || config('database.default') !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:'
    || config('cache.default') !== 'array' || config('mail.default') !== 'array'
    || config('queue.default') !== 'sync' || config('session.driver') !== 'array') {
    throw new RuntimeException('Requires production mode with isolated memory-only services.');
}
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}
echo json_encode(config('auth.accounts')).PHP_EOL;
$failed = 0;
$post = function (string $action, array $body, array $expected) use ($kernel, &$failed) {
    Auth::guard('api')->unsetToken();
    Auth::forgetGuards();
    $request = Request::create('https://api.example.test/api/v1/auth/'.$action, 'POST', $body,
        [], [], ['HTTP_ACCEPT' => 'application/json']);
    $request->headers->set('X-Request-Timestamp', (string) now()->timestamp);
    $request->headers->set('X-Request-Nonce', bin2hex(random_bytes(16)));
    $response = $kernel->handle($request);
    $status = $response->getStatusCode();
    $kernel->terminate($request, $response);
    $ok = in_array($status, $expected, true);
    echo $action.' '.$status.($ok ? ' PASS' : ' FAIL').PHP_EOL;
    $failed += (int) ! $ok;
    return $response->getContent();
};

$user = User::factory()->create(['password' => 'Initial!Choice12']);
$user->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
$email = $user->email;
$password = 'Initial!Choice12';
$post('login', compact('email', 'password'), [200]);
foreach (['short' => 'Abc1!', 'missing mixed case' => 'lowercaseonly1!', 'missing symbol' => 'UpperLower1234',
    'compliant' => 'ValidChoice42!'] as $name => $value) {
    echo $name.' ';
    $post('reset-password', ['email' => $email, 'token' => Password::createToken($user->refresh()),
        'password' => $value, 'password_confirmation' => $value], [$name === 'compliant' ? 200 : 422]);
}
for ($i = 1; $i <= 6; $i++) {
    $password = $i === 6 ? 'ValidChoice42!' : 'invalid-password';
    $expected = $i === 6 ? [423, 429] : [401];
    $existing = $post('login', compact('email', 'password'), $expected);
    $missing = $post('login', ['email' => 'absent@example.test', 'password' => $password], $expected);
    if ($existing !== $missing) {
        throw new RuntimeException('Response parity failed.');
    }
}
echo 'Status mismatches '.$failed.PHP_EOL;
exit((int) ($failed !== 0));

<?php

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\Support\IsolatedTestDatabase;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
[$userId, $method, $uri, $payload] = array_slice($argv, 1);
$request = Request::create($uri, $method, server: [
    'HTTP_ACCEPT' => 'application/json',
    'CONTENT_TYPE' => 'application/json',
], content: $payload);
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

IsolatedTestDatabase::verify($app);
if (! env('RUN_MYSQL_ATTENDANCE_CONCURRENCY')) {
    exit(1);
}

config(['jwt.secret' => str_repeat('test-secret-', 8)]);
Carbon::setTestNow(Carbon::parse('2026-11-25 10:00:00', 'Asia/Damascus'));
Queue::fake();
auth('api')->setUser(User::findOrFail($userId));

$request->headers->set('X-Request-Timestamp', (string) now()->timestamp);
$request->headers->set('X-Request-Nonce', bin2hex(random_bytes(16)));
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode()], JSON_THROW_ON_ERROR);

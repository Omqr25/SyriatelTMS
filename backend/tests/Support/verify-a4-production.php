<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Kernel::class);
if (! $app->environment('production') || config('cache.default') !== 'array'
    || config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Use production mode with an isolated in-memory database and cache.');
}

Carbon::setTestNow(now()->startOfSecond());
config(['api_security.ip_per_minute' => 6]);
$time = ['HTTP_X_REQUEST_TIMESTAMP' => (string) now()->timestamp];
$write = $time + ['HTTP_X_REQUEST_NONCE' => bin2hex(random_bytes(16))];
foreach ([
    ['GET', 'password-policy', [], 422],
    ['GET', 'password-policy', ['HTTP_X_REQUEST_TIMESTAMP' => (string) (now()->timestamp - 121)], 422],
    ['GET', 'password-policy', $time, 200],
    ['POST', 'login', $time, 422],
    ['POST', 'login', $write, 422], // Fresh request reaches the empty-body validation.
    ['POST', 'login', $write, 409],
    ['GET', 'password-policy', $time, 429],
    ['GET', 'password-policy', $time, 200],
] as [$method, $path, $headers, $expected]) {
    $request = Request::create('https://api.example.test/api/v1/auth/'.$path, $method, server: $headers + [
        'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'https://portal.example.test',
    ]);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    echo $method.' '.$path.' '.$response->getStatusCode().PHP_EOL;
    if ($response->getStatusCode() !== $expected) exit(1);
    if ($expected === 429) {
        if ($response->headers->get('Retry-After') !== '60'
            || ! str_contains($response->headers->get('Access-Control-Expose-Headers', ''), 'Retry-After')) exit(1);
        Carbon::setTestNow(now()->addMinute());
    }
}

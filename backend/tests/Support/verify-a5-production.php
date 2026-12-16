<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Artisan, DB};

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Kernel::class);
if (! $app->isProduction() || $app->configurationIsCached()
    || config('database.default') !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:'
    || config('cache.default') !== 'array' || config('session.driver') !== 'array'
    || config('mail.default') !== 'array' || config('queue.default') !== 'sync') {
    throw new RuntimeException('Use isolated production mode with in-memory services.');
}
if (Artisan::call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}

$check = function (string $method, string $path, int $status, array $headers = [], ?string $reason = null) use ($kernel) {
    $request = Request::create('https://api.example.test'.$path, $method, server: $headers + [
        'HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'UnknownClient/1',
    ]);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $actual = $response->getStatusCode();
    echo "$method $path $actual\n";
    if ($actual !== $status || ($reason && (json_decode($response->getContent(), true)['reason'] ?? null) !== $reason)) {
        throw new RuntimeException("Expected $status $reason");
    }
};

$read = ['HTTP_X_REQUEST_TIMESTAMP' => (string) now()->timestamp];
$write = $read + ['HTTP_X_REQUEST_NONCE' => bin2hex(random_bytes(16))];
$check('POST', '/resend/webhook', 404);
$check('GET', '/api/health-check', 200);
$check('GET', '/api/v1/gallery', 200, $read);
$check('GET', '/api/v1/training_program', 200, $read);
$check('GET', '/api/v1/training_program/openProgram?include=application_form', 403, $read, 'application_verification_required');
$check('GET', '/api/v1/notification/unread-count', 401, $read);
$check('GET', '/storage/a5-private', 404);
$check('PUT', '/storage/a5-private?upload=1', 404);
$check('POST', '/api/v1/auth/reset-password', 422, [], 'invalid_freshness');
$check('POST', '/api/v1/application', 403, $write, 'application_verification_required');
$check('POST', '/api/v1/application', 409, $write, 'replayed_request');

foreach (['/', '/reset-password', '/up'] as $path) {
    foreach (['text/html', 'application/json'] as $accept) {
        $request = Request::create('https://api.example.test'.$path, server: ['HTTP_ACCEPT' => $accept]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $media = explode(';', $response->headers->get('Content-Type'))[0];
        echo "GET $path $accept ".$response->getStatusCode()." $media\n";
        $json = $path === '/up' && $accept === 'application/json';
        if ($response->getStatusCode() !== 200 || $media !== ($json ? 'application/json' : 'text/html')
            || ($json && json_decode($response->getContent(), true) !== ['status' => 'up'])) {
            throw new RuntimeException("Unexpected response for $path");
        }
    }
}

// A failing health listener must not disclose diagnostics through content negotiation.
$app['events']->listen(\Illuminate\Foundation\Events\DiagnosingHealth::class, static function () {
    throw new RuntimeException('synthetic health diagnostic');
});
$request = Request::create('https://api.example.test/up', server: ['HTTP_ACCEPT' => 'application/json']);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
$body = json_decode($response->getContent(), true);
if ($response->getStatusCode() !== 500 || array_keys($body) !== ['message']
    || str_contains($body['message'], 'synthetic health diagnostic')) {
    throw new RuntimeException('Unexpected health failure envelope');
}
echo "GET /up application/json 500 sanitized message\n";

<?php

// Run from backend/ in a fresh CLI process with uncached config.
use App\Models\User;
use App\Services\Auth\PasswordLink;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';

foreach ([
    ['production', 'http://api.example.test', '', null],
    ['production', 'https://api.example.test', 'http://portal.example.test', null],
    ['production', 'https://api.example.test', '', 'https://api.example.test'],
    ['production', 'https://api.example.test', 'https://portal.example.test', 'https://portal.example.test'],
    ['local', 'http://localhost', 'http://localhost:5173', 'http://localhost:5173'],
] as [$environment, $api, $frontend, $expected]) {
    foreach (['APP_ENV' => $environment, 'APP_URL' => $api, 'FRONTEND_URL' => $frontend] as $name => $value) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }
    $app = require 'bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    if (!$app->environment($environment) || $app->configurationIsCached()) {
        throw new RuntimeException('Expected fresh configuration');
    }
    $user = new User(['email' => 'example@example.test']);
    foreach ([true, false] as $activation) {
        try {
            $url = PasswordLink::url($user, 'fixture', $activation);
        } catch (RuntimeException $e) {
            if ($expected !== null || !str_contains($e->getMessage(), 'secure password link origin')) {
                throw $e;
            }
            echo "$environment rejected ".($frontend ?: $api).PHP_EOL;
            continue;
        }
        if ($expected === null || !str_starts_with($url, $expected.'/reset-password?')) {
            throw new RuntimeException('Unexpected password URL');
        }
        echo "$environment generated $url".PHP_EOL;
    }
}

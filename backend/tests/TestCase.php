<?php

namespace Tests;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\IsolatedTestDatabase;

abstract class TestCase extends BaseTestCase
{
    // Mirror the API client. Raw protocol tests turn this off to exercise missing headers.
    protected bool $sendFreshnessHeaders = true;

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if ($this->sendFreshnessHeaders && str_contains($uri, '/api/v1/')) {
            $server += [
                'HTTP_X_REQUEST_TIMESTAMP' => (string) now()->timestamp,
                'HTTP_X_REQUEST_NONCE' => bin2hex(random_bytes(16)),
            ];
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    public function createApplication()
    {
        $app = parent::createApplication();
        IsolatedTestDatabase::verify($app);
        // Laravel normally disables console command events during tests.
        $app->make(Kernel::class)->rerouteSymfonyCommandEvents();

        $app['events']->listen(CommandStarting::class, static function (CommandStarting $event) use ($app): void {
            if ($event->command === 'db:wipe' || str_starts_with($event->command ?? '', 'migrate')) {
                $connection = $event->input->hasOption('database') ? $event->input->getOption('database') : null;
                IsolatedTestDatabase::verify($app, $connection);
            }
        });

        return $app;
    }
}

<?php

// Run from backend with APP_ENV=production DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$connection = DB::connection();
if (! $app->environment('production') || $connection->getDriverName() !== 'sqlite'
    || $connection->getDatabaseName() !== ':memory:' || config('cache.default') !== 'array') {
    throw new RuntimeException('Run only in production mode with in-memory SQLite and array cache.');
}
foreach (['migrate', 'db:seed', 'db:seed'] as $command) {
    if ($kernel->call($command, ['--force' => true]) !== 0) {
        throw new RuntimeException($kernel->output());
    }
}
$counts = [];
foreach (['roles', 'users', 'user_roles', 'trainers', 'trainees', 'applications'] as $table) {
    $counts[$table] = DB::table($table)->count();
}
echo $app->environment().' '.json_encode($counts).PHP_EOL;
exit(array_values($counts) === [3, 0, 0, 0, 0, 0] ? 0 : 1);

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_seeds_roles_without_demo_users(): void
    {
        $this->app['env'] = 'production';
        app(\Database\Seeders\DatabaseSeeder::class)->run();
        app(\Database\Seeders\DatabaseSeeder::class)->run();

        $this->assertDatabaseCount('roles', 3);
        $this->assertDatabaseCount('users', 0);
    }
}

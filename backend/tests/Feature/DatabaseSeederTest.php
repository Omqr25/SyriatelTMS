<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_blocks_demo_credentials_and_test_notifications(): void
    {
        $this->app['env'] = 'production';
        $this->assertFalse(Hash::check('12345678', User::factory()->make()->password));
        $this->artisan('fcm:test')->expectsOutput('Test notifications are disabled outside development and testing.')
            ->assertFailed();
    }

    public function test_production_seeds_roles_without_demo_users(): void
    {
        $this->app['env'] = 'production';
        app(\Database\Seeders\DatabaseSeeder::class)->run();
        app(\Database\Seeders\DatabaseSeeder::class)->run();

        $this->assertDatabaseCount('roles', 3);
        $this->assertDatabaseCount('users', 0);
    }
}

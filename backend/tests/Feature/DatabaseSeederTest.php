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

    public function test_local_and_production_seed_roles_without_demo_records(): void
    {
        foreach (['local', 'production'] as $environment) {
            $this->app['env'] = $environment;
            $this->seed(\Database\Seeders\DatabaseSeeder::class);
            $this->seed(\Database\Seeders\DatabaseSeeder::class);

            $this->assertDatabaseCount('roles', 3);
            foreach (['users', 'user_roles', 'departments', 'training_programs', 'applications', 'trainees', 'announcements'] as $table) {
                $this->assertDatabaseCount($table, 0);
            }
        }
    }
}

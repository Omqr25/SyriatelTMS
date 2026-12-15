<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class A4ApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const POLICY = '/api/v1/auth/password-policy';
    private const LOGIN = '/api/v1/auth/login';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sendFreshnessHeaders = false;
        $this->freezeSecond();
        config(['jwt.secret' => bin2hex(random_bytes(48))]);
    }

    private function stamp(int $offset = 0): array
    {
        return ['X-Request-Timestamp' => (string) (now()->timestamp + $offset)];
    }

    private function write(int $offset = 0): array
    {
        return $this->stamp($offset) + ['X-Request-Nonce' => bin2hex(random_bytes(16))];
    }

    public function test_route_inventory_covers_every_v1_request_and_private_account(): void
    {
        Artisan::call('route:list', ['--path' => 'api/v1', '--json' => true]);
        $routes = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $this->assertContains(CheckApiRequest::class, $route['middleware'], $route['uri']);
            if (in_array('auth:api', $route['middleware'], true)) {
                $this->assertContains('throttle:api-account', $route['middleware'], $route['uri']);
            }
        }
    }

    public function test_timestamp_boundaries_and_read_retries(): void
    {
        $this->getJson(self::POLICY)->assertUnprocessable();
        foreach (['bad', '1e9', now()->timestamp.'000', now()->timestamp - 121, now()->timestamp + 121] as $time) {
            $this->getJson(self::POLICY, ['X-Request-Timestamp' => (string) $time])
                ->assertUnprocessable()->assertJsonPath('reason', 'invalid_freshness');
        }
        foreach ([-120, 0, 120] as $seconds) {
            $this->getJson(self::POLICY, $this->stamp($seconds))->assertOk();
        }
        $same = $this->write();
        $this->getJson(self::POLICY, $same)->assertOk();
        $this->getJson(self::POLICY, $same)->assertOk();
        $this->getJson('/api/health-check')->assertOk();
        $this->get('/api/v1/gallery/999999/image')->assertNotFound();
        $this->getJson('/api/v1/application/trainer/assigned', $this->stamp())->assertUnauthorized();
        $this->getJson('/api/v1/application/trainer/interview', $this->stamp())->assertUnauthorized();
    }

    public function test_writes_logout_and_exact_legacy_get_actions_reject_missing_and_replayed_nonces(): void
    {
        foreach ([
            ['POST', 'auth/activity'], ['PATCH', 'notification/read-all'], ['PUT', 'trainer/1'],
            ['DELETE', 'trainer/1'], ['GET', 'auth/logout'], ['GET', 'application/activateTrainee/1'],
            ['GET', 'application/1/assign/2'], ['GET', 'application/acceptOrRejectApplicant/1/rejected'],
            ['GET', 'application/trainer/1/accepted'], ['HEAD', 'auth/logout'],
        ] as [$method, $path]) {
            $url = '/api/v1/'.$path;
            $this->json($method, $url, [], $this->stamp())->assertUnprocessable();
            $headers = $this->write();
            $this->json($method, $url, [], $headers)->assertUnauthorized();
            $this->json($method, $url, [], $headers)->assertConflict();
        }
    }

    public function test_nonce_survives_until_the_last_acceptable_second_and_a_fresh_retry_works(): void
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['role' => 'HR']));
        $body = ['email' => $user->email, 'password' => '12345678'];
        $this->postJson(self::LOGIN, $body, $this->stamp() + ['X-Request-Nonce' => 'bad'])->assertUnprocessable();
        $this->postJson(self::LOGIN, $body, $this->write(-121))->assertUnprocessable();
        $headers = $this->write(120);
        $jwt = $this->postJson(self::LOGIN, $body, $headers)->assertOk()->json('data.token');
        $this->travel(240)->seconds();
        $this->postJson(self::LOGIN, $body, $headers)->assertConflict()->assertJsonPath('reason', 'replayed_request');
        $this->assertDatabaseCount('security_audit_events', 1);
        $this->postJson(self::LOGIN, $body, $this->write())->assertOk();
        $this->withToken($jwt)->getJson('/api/v1/notification/unread-count', $this->stamp())->assertOk();
        $logout = $this->write();
        $this->getJson('/api/v1/auth/logout', $logout)->assertOk();
        $this->getJson('/api/v1/auth/logout', $logout)->assertConflict();
    }

    public function test_shared_ip_budget_counts_denials_exposes_retry_after_and_recovers(): void
    {
        config(['api_security.ip_per_minute' => 2]);
        $this->getJson(self::POLICY)->assertUnprocessable();
        $this->getJson(self::POLICY, $this->stamp())->assertOk();
        $response = $this->getJson('/api/v1/gallery', $this->stamp() + ['Origin' => 'https://portal.example.test'])
            ->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->assertStringContainsString('Retry-After', $response->headers->get('Access-Control-Expose-Headers'));
        $this->travel(60)->seconds();
        $this->getJson(self::POLICY, $this->stamp())->assertOk();
    }

    public function test_database_cache_pruning_keeps_live_nonces_and_unrelated_keys(): void
    {
        config(['cache.default' => 'database']);
        $headers = $this->write();
        $this->postJson('/api/v1/auth/activity', [], $headers)->assertUnauthorized();
        $this->postJson('/api/v1/auth/activity', [], $headers)->assertConflict();
        $cache = \Illuminate\Support\Facades\Cache::store();
        $cache->put('export:handoff:expired', 'expired', 1);
        $cache->put('other', 'unrelated', 1);
        $prefix = $cache->getStore()->getPrefix();
        $this->travel(2)->seconds();
        $this->artisan('api:prune-credentials')->assertSuccessful();
        $this->assertDatabaseMissing('cache', ['key' => $prefix.'export:handoff:expired']);
        $this->assertDatabaseHas('cache', ['key' => $prefix.'other']);
        $this->postJson('/api/v1/auth/activity', [], $headers)->assertConflict();
        $this->travel(120)->seconds();
        $this->artisan('api:prune-credentials')->assertSuccessful();
        $this->assertDatabaseMissing('cache', ['key' => $prefix.'api-nonce:'.$headers['X-Request-Nonce']]);
    }

    public function test_authenticated_quota_follows_account_across_ips(): void
    {
        config(['api_security.account_per_minute' => 1]);
        $user = User::factory()->create();
        $jwt = $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => '12345678'], $this->write())
            ->assertOk()->json('data.token');
        $url = '/api/v1/notification/unread-count';
        $this->withToken($jwt)->getJson($url, $this->stamp())->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])->getJson($url, $this->stamp())
            ->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->travel(60)->seconds();
        $this->getJson($url, $this->stamp())->assertOk();
    }
}

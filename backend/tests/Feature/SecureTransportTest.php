<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class SecureTransportTest extends TestCase
{
    private const HTTPS = ['X-Forwarded-Proto' => 'https'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'production';
        config(['app.trusted_proxy_ips' => ['192.0.2.1']]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
    }

    public function test_only_https_from_an_explicit_proxy_reaches_application_routes(): void
    {
        foreach (['/', '/reset-password', '/api/v1/auth/password-policy', '/up'] as $path) {
            $this->get('http://localhost'.$path)->assertForbidden();
            $this->get('http://localhost'.$path, self::HTTPS)->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2']);
        $this->get('https://localhost/')->assertForbidden();
        $this->get('https://localhost/reset-password', self::HTTPS)->assertForbidden();
        $this->postJson('/api/v1/auth/login', [], self::HTTPS + ['X-Forwarded-For' => '192.0.2.1'])->assertForbidden();
        $this->post('/resend/webhook', [], self::HTTPS)->assertForbidden();
        $this->get('/storage/example.pdf', self::HTTPS)->assertForbidden();
        $this->options('/api/v1/auth/login', [], [
            'Origin' => 'https://portal.example.test', 'Access-Control-Request-Method' => 'POST',
        ])->assertForbidden();
    }

    public function test_tls_on_the_origin_hop_cannot_replace_an_unambiguous_https_protocol(): void
    {
        $this->get('https://localhost/', ['Forwarded' => 'proto=https'])->assertForbidden();
        foreach (['http', 'on', 'ssl', '1', 'https,http', 'http, https', 'https, https'] as $proto) {
            $this->get('https://localhost/', ['X-Forwarded-Proto' => $proto])->assertForbidden();
        }
    }

    public function test_only_the_protocol_is_trusted_for_ipv4_and_ipv6_proxies(): void
    {
        config(['app.trusted_proxy_ips' => [' 192.0.2.0/24 ', '2001:db8::/48', '::1/128']]);
        Route::get('/transport-test', fn (Request $request) => [$request->ip(), $request->getHost(), $request->getPort()]);
        $headers = self::HTTPS + [
            'Forwarded' => 'for=203.0.113.1;host=spoof.test',
            'X-Forwarded-For' => '203.0.113.1',
            'X-Forwarded-Host' => 'spoof.test',
            'X-Forwarded-Port' => '1234',
        ];
        foreach (['192.0.2.5', '2001:db8::5', '::1'] as $peer) {
            $this->withServerVariables(['REMOTE_ADDR' => $peer])->get('http://localhost/transport-test', $headers)
                ->assertOk()->assertExactJson([$peer, 'localhost', 443])->assertHeader('X-Request-ID');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1::5'])->get('/transport-test', $headers)->assertForbidden();
    }

    public function test_missing_or_invalid_configuration_trusts_nobody_even_after_a_valid_request(): void
    {
        $this->get('/', self::HTTPS)->assertOk();
        foreach ([[], null, '*', ['*'], ['REMOTE_ADDR'], ['0.0.0.0/0'], ['::/0']] as $proxies) {
            config(['app.trusted_proxy_ips' => $proxies]);
            $this->get('/', self::HTTPS)->assertForbidden();
        }

        foreach (['', '0', null, '**', 'PRIVATE_SUBNETS', 'private_ranges', 'proxy.test', '192.0.2.999',
            '192.0.2.1/0', '192.0.2.1/33', '192.0.2.1/', '192.0.2.1/24/1', '::/00', '::/-1', '::/129'] as $invalid) {
            config(['app.trusted_proxy_ips' => ['192.0.2.1', $invalid]]);
            $this->get('/', self::HTTPS)->assertForbidden();
            $this->assertSame([], Request::getTrustedProxies());
        }
    }

    public function test_only_loopback_health_probes_can_use_plain_http_in_production(): void
    {
        config(['app.trusted_proxy_ips' => ['invalid']]);
        $this->get('/up', ['X-Forwarded-For' => '127.0.0.1'])->assertForbidden();
        foreach (['127.0.0.1', '::1'] as $peer) {
            $this->withServerVariables(['REMOTE_ADDR' => $peer]);
            $this->get('/up')->assertOk();
            $this->head('/up')->assertOk();
            $this->post('/up')->assertForbidden();
            $this->get('/up', ['X-Forwarded-Proto' => 'http'])->assertForbidden();
            $this->get('/up/other')->assertForbidden();
            $this->get('/')->assertForbidden();
        }
    }

    public function test_local_development_keeps_http_without_proxy_configuration(): void
    {
        config(['app.trusted_proxy_ips' => []]);
        foreach (['local', 'development', 'testing'] as $environment) {
            $this->app['env'] = $environment;
            $this->get('http://localhost/')->assertOk();
            $this->get('http://localhost/reset-password')->assertOk();
            $this->get('http://localhost/api/v1/auth/password-policy')->assertOk();
        }
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

final class TrustedProxyCheckTest extends TestCase
{
    public function test_empty_and_explicit_proxy_lists_pass(): void
    {
        foreach ([[], ['192.0.2.1', '192.0.2.0/24', '192.0.2.1/32', '2001:db8::1', '2001:db8::/48', '::1/128']] as $proxies) {
            config(['app.trusted_proxy_ips' => $proxies]);
            $this->artisan('tms:check-trusted-proxies')->assertSuccessful();
        }
    }

    public function test_check_reports_invalid_or_unrestricted_entries_without_changing_trust(): void
    {
        foreach (['*', 'REMOTE_ADDR', 'private_ranges', 'example.test', '0.0.0.0/0', '::/0', '::/129',
            '192.0.2.1/33', '192.0.2.1/', '192.0.2.1/-1', '192.0.2.1/24/1'] as $invalid) {
            $proxies = ['192.0.2.1', $invalid];
            config(['app.trusted_proxy_ips' => $proxies]);
            $this->artisan('tms:check-trusted-proxies')
                ->expectsOutput('Invalid or unrestricted TRUSTED_PROXY_IPS entry at position 2.')
                ->assertFailed();
            $this->assertSame($proxies, config('app.trusted_proxy_ips'));
        }
    }
}

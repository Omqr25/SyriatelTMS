<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireSecureTransport
{
    public function handle(Request $request, Closure $next): Response
    {
        // Replace Laravel's automatic proxy discovery. Never trust forwarded client IPs or hosts.
        Request::setTrustedProxies($this->trustedProxies(), Request::HEADER_X_FORWARDED_PROTO);

        if (app()->environment('local', 'development', 'testing') || $this->isLocalHealthCheck($request)) {
            return $next($request);
        }

        if (! $request->isFromTrustedProxy()
            || $request->headers->all('X-Forwarded-Proto') !== ['https']
            || ! $request->isSecure()) {
            abort(403, 'HTTPS via a trusted proxy required.');
        }

        return $next($request);
    }

    private function isLocalHealthCheck(Request $request): bool
    {
        return $request->getPathInfo() === '/up'
            && in_array($request->getRealMethod(), ['GET', 'HEAD'], true)
            && in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && ! $request->headers->has('Forwarded')
            && ! $request->headers->has('X-Forwarded-For')
            && ! $request->headers->has('X-Forwarded-Proto');
    }

    private function trustedProxies(): array
    {
        $proxies = config('app.trusted_proxy_ips');
        if (! is_array($proxies)) {
            return [];
        }

        // An invalid list trusts nobody, without preventing console or worker startup.
        foreach ($proxies as $index => $proxy) {
            if (! is_string($proxy)) {
                return [];
            }

            $proxies[$index] = trim($proxy, " \t");
            [$ip, $prefix] = array_pad(explode('/', $proxies[$index], 2), 2, null);
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                return [];
            }

            $max = str_contains($ip, ':') ? 128 : 32;
            if ($prefix !== null && (! preg_match('/^[1-9][0-9]{0,2}$/D', $prefix) || (int) $prefix > $max)) {
                return [];
            }
        }

        return $proxies;
    }
}

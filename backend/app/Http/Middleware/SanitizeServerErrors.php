<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SanitizeServerErrors
{
    private const SAFE_HEADERS = [
        'retry-after', 'www-authenticate', 'allow',
        'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset', 'ratelimit', 'ratelimit-policy',
        'vary', 'access-control-allow-origin', 'access-control-allow-credentials', 'access-control-expose-headers',
        'content-security-policy', 'content-security-policy-report-only', 'strict-transport-security',
        'x-frame-options', 'x-content-type-options', 'referrer-policy', 'permissions-policy',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        return self::sanitize($request, $next($request));
    }

    public static function sanitize(Request $request, Response $response): Response
    {
        if (! $response->isServerError()) {
            return $response;
        }

        $status = $response->getStatusCode();
        $locale = $request->getPreferredLanguage([app()->getLocale(), 'en', 'ar']);
        $message = __('messages.error.server_error', [], $locale);
        $type = strtolower(trim(explode(';', $response->headers->get('Content-Type', 'text/html'), 2)[0]));

        $headers = array_intersect_key($response->headers->all(), array_flip(self::SAFE_HEADERS));
        $headers['cache-control'] = 'no-store, private';

        if ($response instanceof JsonResponse || $type === 'application/json' || str_ends_with($type, '+json')) {
            $body = json_decode((string) $response->getContent(), true);
            $payload = ['message' => $message];
            if (is_array($body)) {
                // Preserve the application's error envelope without copying diagnostics.
                foreach (['code' => $status, 'data' => null, 'errors' => []] as $key => $value) {
                    if (array_key_exists($key, $body)) {
                        $payload[$key] = $value;
                    }
                }
            }

            return new JsonResponse($payload, $status, $headers);
        }

        $headers['content-type'] = [$type === 'text/html' ? 'text/html; charset=UTF-8' : 'text/plain; charset=UTF-8'];

        return new Response($type === 'text/html' ? '<p>'.e($message).'</p>' : $message, $status, $headers);
    }
}

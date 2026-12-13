<?php

namespace App\Services\Auth;

use App\Models\User;
use RuntimeException;

final class PasswordLink
{
    public static function ensureDeliveryConfigured(): void
    {
        self::baseUrl();
        if (app()->environment('local', 'development', 'testing')) {
            return;
        }

        $pending = [config('mail.default')];
        $checked = [];
        while ($pending) {
            $name = array_pop($pending);
            if (isset($checked[$name])) {
                continue;
            }
            $checked[$name] = true;
            $mailer = config("mail.mailers.$name");
            if (($mailer['transport'] ?? null) === 'log') {
                throw new RuntimeException('Account links require a non-logging mail transport.');
            }
            array_push($pending, ...($mailer['mailers'] ?? []));
        }
    }

    private static function baseUrl(): string
    {
        $base = rtrim(config('app.frontend_url') ?: config('app.url'), '/');
        $parts = parse_url($base);
        $local = app()->environment('local', 'development', 'testing');
        if (! filter_var($base, FILTER_VALIDATE_URL) || empty($parts['host'])
            || ! in_array($parts['scheme'] ?? '', $local ? ['http', 'https'] : ['https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
            || str_contains($base, '\\')) {
            throw new RuntimeException('Configure a secure password link origin in FRONTEND_URL or APP_URL.');
        }

        return $base;
    }

    public static function url(User $user, string $token, bool $activation = false): string
    {
        return self::baseUrl().'/reset-password?'.http_build_query([
            'token' => $token, 'email' => $user->email, 'activate' => $activation ? 1 : null,
        ]);
    }
}

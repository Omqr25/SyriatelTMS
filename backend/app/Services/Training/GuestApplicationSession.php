<?php

namespace App\Services\Training;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class GuestApplicationSession
{
    public static function issue(): string
    {
        $token = bin2hex(random_bytes(32));
        DB::table('guest_application_sessions')->insert([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    public static function check(?string $token): void
    {
        if (strlen($token ?? '') !== 64 || ! self::active($token)->exists()) {
            self::reject();
        }
    }

    // The caller must consume inside the application insert transaction.
    public static function consume(string $token): void
    {
        if (self::active($token)->delete() !== 1) {
            self::reject();
        }
    }

    private static function active(string $token): Builder
    {
        return DB::table('guest_application_sessions')
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now());
    }

    private static function reject(): never
    {
        abort(response()->json(['reason' => 'application_verification_required'], 403));
    }
}

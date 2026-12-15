<?php

namespace App\Services\Training\ApplicantExport;

use App\Services\Audit\AccessDenial;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

final class ExportCredential
{
    public static function issue(string $purpose, string $snapshot, int $artifact, int $expires): string
    {
        $credential = bin2hex(random_bytes(32));
        $key = self::key($purpose, $snapshot, $artifact, $credential);
        $ttl = $expires - now()->timestamp;
        abort_if($ttl <= 0, 401);
        abort_unless(Cache::put($key, Crypt::encryptString((string) auth('api')->getToken()), $ttl), 503);

        return $credential;
    }

    public static function resolve(string $purpose, string $snapshot, int $artifact, mixed $credential): string
    {
        AccessDenial::unless(is_string($credential) && preg_match('/^[a-f0-9]{64}$/D', $credential), 401);
        $key = self::key($purpose, $snapshot, $artifact, $credential);
        $encrypted = Cache::get($key);
        AccessDenial::unless(is_string($encrypted), 401);
        if ($purpose === 'handoff') {
            // DatabaseStore::forget can return true even after another reader deleted the key.
            AccessDenial::unless(Cache::add($key.':used', 1, 61), 401);
            Cache::forget($key);
        }
        try {
            return Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            AccessDenial::reject(401);
        }
    }

    private static function key(string $purpose, string $snapshot, int $artifact, string $credential): string
    {
        return 'export:'.$purpose.':'.$snapshot.':'.$artifact.':'.hash('sha256', $credential);
    }
}

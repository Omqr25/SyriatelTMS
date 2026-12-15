<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class VerifyApplicationTurnstile
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->input('cf-turnstile-response');
        if (! is_string($token) || trim($token) === '' || strlen($token) > 2048) {
            $this->reject();
        }

        $secret = config('services.turnstile.secret');
        $hostname = config('services.turnstile.hostname');
        $unavailable = response()->json(['message' => __('messages.turnstile_unavailable')], 503);
        if (blank($secret) || blank($hostname)) {
            Log::warning('Turnstile verification unavailable.', ['reason' => 'missing_configuration']);

            return $unavailable;
        }

        try {
            $response = Http::asForm()->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Turnstile verification unavailable.', [
                'reason' => 'connection_failed',
                'exception' => $exception::class,
            ]);

            return $unavailable;
        }

        if (! $response->ok() || ! is_array($response->json())) {
            Log::warning('Turnstile verification unavailable.', [
                'reason' => 'unexpected_response',
                'status' => $response->status(),
            ]);

            return $unavailable;
        }

        $errors = (array) $response->json('error-codes', []);
        $providerError = in_array('internal-error', $errors, true);
        $invalidSecret = in_array('missing-input-secret', $errors, true) || in_array('invalid-input-secret', $errors, true);
        if ($response->json('success') === false && ($providerError || $invalidSecret)) {
            Log::warning('Turnstile verification unavailable.', [
                'reason' => $providerError ? 'provider_error' : 'invalid_secret',
            ]);

            return $unavailable;
        }

        if ($response->json('success') !== true
            || $response->json('hostname') !== $hostname
            || $response->json('action') !== 'trainee_register') {
            $this->reject();
        }

        return $next($request);
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['cf-turnstile-response' => __('messages.turnstile_failed')]);
    }
}

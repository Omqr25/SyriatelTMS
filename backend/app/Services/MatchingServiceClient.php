<?php

namespace App\Services;

use App\Services\Audit\AuditRequestContext;
use App\Services\Matching\MatchingServiceException;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class MatchingServiceClient
{
    public static function configured(): bool
    {
        return filled(config('services.matching.url')) && filled(config('services.matching.api_key'));
    }

    public function ingest(string $content, string $filename, array $metadata): array
    {
        return $this->json('/api/v1/candidates/ingest', [
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ], fn (PendingRequest $request) => $request->attach('cv_file', $content, $filename));
    }

    public function embed(array $payload): array
    {
        return $this->json('/api/v1/positions/embed', $payload);
    }

    public function checkLock(array $payload): array
    {
        return $this->json('/api/v1/allocations/check-lock', $payload,
            fn (PendingRequest $request) => $request->timeout(8)->retry(1, throw: false));
    }

    public function recommend(array $payload): array
    {
        return $this->json('/api/v1/allocations/recommend', $payload);
    }

    public function assess(array $payload): array
    {
        return $this->json('/api/v1/allocations/assess', $payload);
    }

    public function registry(array $payload): array
    {
        return $this->json('/api/v1/allocations/registry', $payload);
    }

    public function previewRegistry(array $payload): array
    {
        return $this->json('/api/v1/allocations/registry/preview', $payload);
    }

    public function suggestions(array $payload): array
    {
        return $this->json('/api/v1/allocations/suggestions', $payload,
            fn (PendingRequest $request) => $request->connectTimeout(1)->timeout(4)->retry(1, throw: false));
    }

    public function solve(array $payload): array
    {
        return $this->json('/api/v1/allocations/solve', $payload);
    }

    public function explain(array $payload): array
    {
        return $this->json('/api/v1/allocations/explain', $payload);
    }

    public function ready(): array
    {
        return $this->json('/ready');
    }

    public static function validVectors(mixed $vectors, bool $requireNonZero = false): bool
    {
        if (! is_array($vectors) || count($vectors) !== 3) {
            return false;
        }

        $nonZero = false;
        $dimensions = null;
        foreach (['skills', 'academic', 'practical'] as $facet) {
            $values = $vectors[$facet] ?? null;
            if (! is_array($values) || ! array_is_list($values) || $values === []) {
                return false;
            }
            $dimensions ??= count($values);
            if (count($values) !== $dimensions) {
                return false;
            }
            foreach ($values as $value) {
                if ((! is_float($value) && ! is_int($value)) || ! is_finite($value)) {
                    return false;
                }
                $nonZero = $nonZero || $value != 0;
            }
        }

        return ! $requireNonZero || $nonZero;
    }

    private function json(string $path, ?array $payload = null, ?callable $configure = null): array
    {
        if (! self::configured()) {
            throw new MatchingServiceException('The matching service is not configured.');
        }

        $request = Http::baseUrl(rtrim(config('services.matching.url'), '/'))
            ->withHeaders([
                'X-API-Key' => config('services.matching.api_key'),
                'X-Request-ID' => app(AuditRequestContext::class)->requestId ?? (string) Str::uuid(),
            ])
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(60)
            ->retry(3, 500, static fn (Exception $error): bool => $error instanceof ConnectionException
                || ($error instanceof RequestException && (
                    $error->response->serverError() || in_array($error->response->status(), [408, 429], true)
                )), throw: false);

        $bearerToken = config('services.matching.bearer_token');
        if (filled($bearerToken)) {
            $request = $request->withToken($bearerToken);
        }

        if ($configure !== null) {
            $request = $configure($request);
        }

        try {
            $response = $payload === null ? $request->get($path) : $request->post($path, $payload);
        } catch (ConnectionException) {
            throw new MatchingServiceException('The matching service could not be reached.');
        } catch (RequestException $error) {
            throw $this->httpError($error->response->status());
        }

        if (! $response->successful()) {
            throw $this->httpError($response->status());
        }

        $data = $response->json();
        if (! is_array($data) || array_is_list($data)) {
            throw new MatchingServiceException('The matching service returned an invalid JSON response.');
        }

        return $data;
    }

    private function httpError(int $status): MatchingServiceException
    {
        // Neither the upstream response nor the original request is suitable for queue logs.
        return new MatchingServiceException("The matching service returned HTTP {$status}.", $status);
    }
}

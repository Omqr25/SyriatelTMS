<?php

namespace Tests\Feature;

use App\Exceptions\ErrorException;
use Error;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ServerErrorDisclosureTest extends TestCase
{
    private const MARKER = 'private diagnostic marker';

    public static function serverFailures(): array
    {
        return [
            'runtime exception' => [fn () => throw new RuntimeException(self::MARKER), 500, []],
            'PHP error' => [fn () => throw new Error(self::MARKER), 500, []],
            'HTTP exception' => [fn () => throw new HttpException(503, self::MARKER, headers: ['Retry-After' => '60']), 503, []],
            'business exception' => [fn () => throw new ErrorException(self::MARKER, 500, ['detail' => self::MARKER]), 500, ['data' => null]],
            'database exception' => [fn () => throw new QueryException(
                'sqlite', 'select ?', [self::MARKER], new PDOException(self::MARKER),
            ), 500, ['code' => 500, 'data' => null]],
            'exception with a response' => [
                fn () => throw new HttpResponseException(response()->json([
                    'message' => self::MARKER,
                    'data' => self::MARKER,
                ], 504)), 504, ['data' => null],
            ],
            'explicit response' => [fn () => response()->json([
                'message' => self::MARKER,
                'code' => 502,
                'data' => self::MARKER,
                'trace' => [self::MARKER],
            ], 502), 502, ['code' => 502, 'data' => null]],
        ];
    }

    #[DataProvider('serverFailures')]
    public function test_server_failures_keep_their_status_and_envelope_without_diagnostics(
        callable $route, int $status, array $envelope,
    ): void {
        config(['app.debug' => false]);
        Route::get('/api/test/server-failure', $route);

        $response = $this->getJson('/api/test/server-failure', ['Accept-Language' => 'ar']);
        $response->assertStatus($status)->assertExactJson([
            'message' => __('messages.error.server_error', [], 'ar'),
            ...$envelope,
        ]);

        if ($status === 503) {
            $response->assertHeader('Retry-After', '60');
        }
    }

    public function test_debug_mode_keeps_the_public_response_generic_and_reports_only_safe_context(): void
    {
        config(['app.debug' => true]);
        Log::shouldReceive('error')->once()->with('Unexpected application exception.', \Mockery::on(
            fn (array $context) => array_keys($context) === ['type', 'file', 'line']
                && $context['type'] === Error::class
                && $context['file'] === __FILE__,
        ));
        Route::get('/api/test/server-failure', fn () => throw new Error(self::MARKER));

        $this->getJson('/api/test/server-failure', ['Accept-Language' => 'en'])
            ->assertStatus(500)
            ->assertExactJson(['message' => __('messages.error.server_error', [], 'en')]);
    }

    public function test_default_reporting_is_also_sanitized_without_an_http_kernel(): void
    {
        $this->assertFalse($this->app->resolved(Kernel::class));
        $exception = new RuntimeException(self::MARKER);
        Log::shouldReceive('error')->once()->with('Unexpected application exception.', [
            'type' => RuntimeException::class,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);

        report($exception);
    }

    public function test_replaced_error_body_drops_unsafe_headers_and_keeps_response_controls(): void
    {
        config(['cors.allowed_origins' => ['https://example.test', 'https://other.example.test']]);
        Route::get('/api/test/server-failure', fn () => response()->json(['message' => self::MARKER], 503, [
            'Retry-After' => '60',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Length' => '1234',
            'Content-Encoding' => 'gzip',
            'Content-Digest' => 'sha-256=:AAAA:',
            'Content-Disposition' => 'attachment',
            'Last-Modified' => 'Wed, 01 Jan 2025 00:00:00 GMT',
            'ETag' => '"original"',
            'Cache-Control' => 'public, max-age=600',
            'X-Accel-Redirect' => '/private/original',
            'X-Debug-Details' => self::MARKER,
        ]));

        $this->getJson('/api/test/server-failure', ['Origin' => 'https://example.test'])->assertStatus(503)
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Access-Control-Allow-Origin', 'https://example.test')
            ->assertHeader('Vary', 'Origin')
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('Content-Length')
            ->assertHeaderMissing('Content-Encoding')
            ->assertHeaderMissing('Content-Digest')
            ->assertHeaderMissing('Content-Disposition')
            ->assertHeaderMissing('Last-Modified')
            ->assertHeaderMissing('ETag')
            ->assertHeaderMissing('X-Accel-Redirect')
            ->assertHeaderMissing('X-Debug-Details');
    }

    public function test_explicit_html_server_errors_keep_their_media_type_and_status(): void
    {
        Route::get('/test/server-failure', fn () => response('<pre>'.self::MARKER.'</pre>', 503, ['Retry-After' => '120']));

        $this->get('/test/server-failure', ['Accept-Language' => 'en'])
            ->assertStatus(503)
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Retry-After', '120')
            ->assertSee(__('messages.error.server_error', [], 'en'))
            ->assertDontSee(self::MARKER);
    }

    public function test_client_error_messages_envelopes_and_protocol_headers_are_preserved(): void
    {
        Route::get('/api/test/invalid', fn () => throw ValidationException::withMessages(['name' => 'Name is required.']));
        Route::get('/api/test/conflict', fn () => throw new ErrorException('Record changed.', 409, ['revision' => 2]));
        Route::get('/api/test/challenge', fn () => throw new HttpException(401, 'Sign in.', headers: ['WWW-Authenticate' => 'Bearer']));
        Route::get('/api/test/limited', fn () => throw new HttpException(429, 'Try again.', headers: ['Retry-After' => '10']));

        $this->getJson('/api/test/invalid')->assertUnprocessable()
            ->assertExactJson(['message' => 'Name is required.', 'errors' => ['name' => ['Name is required.']]]);
        $this->getJson('/api/test/conflict')->assertConflict()
            ->assertExactJson(['message' => 'Record changed.', 'data' => ['revision' => 2]]);
        $this->getJson('/api/test/challenge')->assertUnauthorized()
            ->assertExactJson(['message' => 'Sign in.'])->assertHeader('WWW-Authenticate', 'Bearer');
        $this->postJson('/api/test/challenge')->assertStatus(405)->assertHeader('Allow', 'GET, HEAD');
        $this->getJson('/api/test/limited')->assertStatus(429)
            ->assertExactJson(['message' => 'Try again.'])->assertHeader('Retry-After', '10');
    }
}

<?php

use App\Helpers\ApiCode;
use App\Http\Middleware\SanitizeServerErrors;
use App\Http\Middleware\SetAuditRequestContext;
use App\Services\Audit\AccessDenial;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        api: __DIR__.'/../routes/api_v1.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([SetAuditRequestContext::class, SanitizeServerErrors::class]);
        $middleware->api(prepend: [\App\Http\Middleware\RequireSecureTransport::class]);
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\UseApplicantExportToken::class,
        );
        $middleware->prependToPriorityList(
            \App\Http\Middleware\UseApplicantExportToken::class,
            \App\Http\Middleware\CheckApiRequest::class,
        );
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : route('login'));

        // Preserve the exact password entered in settings and the spacing in certificate text.
        $middleware->trimStrings(except: [
            'new_password',
            'new_password_confirmation',
            'configuration.boxes.*.paragraphs.*.*.text',
        ]);

        $middleware->alias([
           'role'=>\App\Http\Middleware\EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Also cover exceptions rendered before the HTTP middleware can run.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            AccessDenial::record($request, $response, $e);

            return SanitizeServerErrors::sanitize($request, $response);
        });

        $exceptions->report(function (Throwable $e) {
            Log::error('Unexpected application exception.', [
                'type' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

        })->stop();

        $exceptions->render(function (AuthenticationException $e) {
            return response()->json(['message' => __('auth.unauthenticated')], 401);
        });

        $exceptions->render(function (HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode(), $e->getHeaders());
        });

        $exceptions->render(function (ValidationException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], $e->status);
        });

        $exceptions->render(function (\App\Exceptions\ErrorException $e) {
            return response()->json(['message'=> $e->message,'data'=>$e->data],$e->errorCode);
        });

        $exceptions->render(function (QueryException $e) {
            $driverCode = $e->errorInfo[1] ?? null;
            $message = match ($driverCode) {
                1062 => 'This record already exists.',
                1451 => 'This record cannot be deleted because it is being used elsewhere.',
                1452 => 'One of the selected related records does not exist.',
                1048 => 'A required field is missing.',
                1264 => 'One of the submitted values is outside the allowed range.',
                1406 => 'One of the submitted values is too long.',
                default => 'A database error occurred. Please try again later.',
            };

            $status = match ($driverCode) {
                1062, 1451, 1452 => 409,
                1048, 1264, 1406 => 422,
                default => 500,
            };

            return response()->json([
                'code' => $status,
                'message' => $message,
                'data' => null,
            ], $status);
        });

        $exceptions->render(function (Exception $e) {
            if ($e instanceof HttpResponseException) {
                return null;
            }

            return response()->json([
                'message' => __('messages.error.server_error'),
            ], ApiCode::INTERNAL_SERVER_ERROR);

        });
    })->create();

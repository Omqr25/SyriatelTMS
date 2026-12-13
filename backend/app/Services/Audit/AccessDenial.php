<?php

namespace App\Services\Audit;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Exceptions\TrainingProgramEnded;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AccessDenial
{
    /** Preserve existing HTTP exceptions and masked responses at explicit access checks. */
    public static function unless(mixed $allowed, int $status): void
    {
        if (! $allowed) {
            self::reject($status);
        }
    }

    public static function reject(int $status): never
    {
        request()->attributes->set('audit.denial', true);
        abort($status);
    }

    /** @template T
     * @param callable(): T $lookup
     * @return T
     */
    public static function scopedLookup(string $type, callable $lookup): mixed
    {
        try {
            return $lookup();
        } catch (ModelNotFoundException $error) {
            request()->attributes->set('audit.scoped_miss', $type);
            throw $error;
        }
    }

    public static function record(Request $request, Response $response, Throwable $error): void
    {
        $route = $request->route();
        $status = $response->getStatusCode();
        if (! $route || ! in_array('auth:api', $route->middleware(), true)
            || ! in_array($status, [401, 403, 404], true) || $request->attributes->get('audit.recorded')) {
            return;
        }
        $scopedMiss = $request->attributes->get('audit.scoped_miss');
        if ($status === 404 && is_string($scopedMiss)) {
            $request->attributes->set('audit.recorded', true);
            app(SecurityAudit::class)->scopedMiss($request->attributes->get('audit.actor'), $scopedMiss);

            return;
        }

        // Laravel wraps Gate exceptions before finalizing the response.
        if (! ($error instanceof AuthenticationException || $error instanceof TrainingProgramEnded
            || $error instanceof AuthorizationException || $error->getPrevious() instanceof AuthorizationException
            || $request->attributes->get('audit.denial'))) {
            return;
        }

        $request->attributes->set('audit.recorded', true);
        $type = match (class_basename($route->getControllerClass() ?? '')) {
            'AuthController' => 'account',
            'ApplicationController' => 'application',
            'CertificateController', 'CertificateArchiveController' => 'certificate',
            'EvaluationController' => 'evaluation',
            'EnglishScoreImportController' => 'english_score_import',
            'VacationRequestController' => 'leave_request',
            'AttendanceRecordsController' => 'attendance_record',
            'AbsenceController' => 'absence',
            'TaskController' => 'task',
            default => 'api_route',
        };
        $id = null;
        foreach ([
            'package' => 'certificate_package', 'certificate' => 'certificate', 'application_id' => 'application',
            'evidence_id' => 'evidence', 'trainee_id' => 'trainee', 'interview' => 'interview',
            'evaluation' => 'evaluation', 'snapshot' => 'applicant_export', 'task_id' => 'task',
            'absence' => 'absence', 'trainee' => 'trainee', 'program' => 'training_program',
        ] as $key => $resource) {
            $value = $route->parameter($key);
            if ($value !== null) {
                $type = $resource;
                // Only retain a resolved model identifier, never arbitrary URL input.
                $id = $value instanceof Model ? $value->getKey() : null;
                break;
            }
        }
        $program = $route->parameter('program');
        app(SecurityAudit::class)->denied($request->attributes->get('audit.actor'), $status, $type, $id,
            $program instanceof \App\Models\TrainingProgram ? $program->id : null);
    }
}

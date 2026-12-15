<?php

namespace App\Http\Middleware;

use App\Services\Audit\AccessDenial;
use Closure;
use App\Services\Training\ApplicantExport\ExportCredential;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use Symfony\Component\HttpFoundation\Response;

final class UseApplicantExportToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $snapshot = $request->route('snapshot');
        $artifact = (int) $request->route('artifact');
        $origin = $request->headers->get('Origin');
        if ($request->isMethod('POST') || $origin !== null) {
            AccessDenial::unless($origin && in_array($origin, [$request->getSchemeAndHttpHost(), ...config('applicant_exports.origins')], true), 403);
        }
        $authorization = $request->headers->get('Authorization');
        if ($request->isMethod('POST')) {
            $token = $request->routeIs('applicant-exports.authorize')
                ? $request->bearerToken()
                : ExportCredential::resolve('handoff', $snapshot, $artifact, $request->post('ticket'), $authorization);
        } else {
            AccessDenial::unless($request->hasValidRelativeSignature(), 403);
            $cookie = $request->cookies->get('tms_export');
            AccessDenial::unless(is_string($cookie) && hash('sha256', $cookie) === $request->query('grant'), 401);
            $token = ExportCredential::resolve('download', $snapshot, $artifact, $cookie, $authorization);
        }

        AccessDenial::unless(is_string($token) && $token !== '' && strlen($token) <= 8192, 401);
        $guard = auth('api');
        $guard->forgetUser();
        try {
            $guard->setToken($token);
        } catch (JWTException) {
            AccessDenial::reject(401);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Services\Audit\AccessDenial;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use Symfony\Component\HttpFoundation\Response;

final class UseApplicantExportToken
{
    public function handle(Request $request, Closure $next): Response
    {
        // Native browser downloads cannot add a bearer header. Limit ticket attempts before authentication.
        if ($request->isMethod('POST')) {
            return app(ThrottleRequests::class)->handle($request, function (Request $request) use ($next) {
                $origin = $request->headers->get('Origin');
                AccessDenial::unless($origin && in_array($origin, [$request->getSchemeAndHttpHost(), ...config('applicant_exports.origins')], true), 403);

                return $this->withToken($request, $next, $request->post('access_token'));
            }, 30, 1, 'export-ticket:');
        }

        AccessDenial::unless($request->hasValidRelativeSignature(), 403);
        $cookie = $request->cookies->get('tms_export');
        AccessDenial::unless(is_string($cookie) && $cookie !== '', 401);
        try {
            $token = Crypt::decryptString($cookie);
        } catch (DecryptException) {
            AccessDenial::reject(401);
        }

        return $this->withToken($request, $next, $token);
    }

    private function withToken(Request $request, Closure $next, mixed $token): Response
    {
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

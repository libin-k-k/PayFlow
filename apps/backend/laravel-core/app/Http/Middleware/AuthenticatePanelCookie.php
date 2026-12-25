<?php

namespace App\Http\Middleware;

use App\Shared\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the merchant and control panels authenticate with an httpOnly cookie.
 * Bearer tokens from API clients stay unchanged. Cookie sessions must send
 * X-PayFlow-Panel so a cross-site form cannot reuse the cookie.
 */
class AuthenticatePanelCookie
{
    public const COOKIE = 'payflow_access_token';

    public const PANEL_HEADER = 'X-PayFlow-Panel';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() !== null) {
            return $next($request);
        }

        $token = $request->cookies->get(self::COOKIE);
        if (! is_string($token) || $token === '') {
            return $next($request);
        }

        if ($request->header(self::PANEL_HEADER) !== '1') {
            return ApiResponse::error(
                'FORBIDDEN',
                'Panel session requests must include the panel header.',
                $request,
                403,
            );
        }

        $request->headers->set('Authorization', 'Bearer '.$token);

        return $next($request);
    }
}

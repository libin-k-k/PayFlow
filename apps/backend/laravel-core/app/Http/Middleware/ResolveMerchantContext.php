<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Shared\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveMerchantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');

        if (! $user instanceof User) {
            return ApiResponse::error(
                'UNAUTHENTICATED',
                'Valid Passport access token is required.',
                $request,
                401,
            );
        }

        $merchant = $user->merchants()->first();

        if ($merchant === null) {
            return ApiResponse::error(
                'MERCHANT_NOT_ASSIGNED',
                'No merchant account is linked to this authenticated user.',
                $request,
                403,
            );
        }

        $request->attributes->set('authenticated_user', $user);
        $request->attributes->set('authenticated_merchant', $merchant);
        $request->attributes->set('authenticated_merchant_id', $merchant->id);

        return $next($request);
    }
}

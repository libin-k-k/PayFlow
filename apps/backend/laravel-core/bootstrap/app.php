<?php

use App\Http\Middleware\AttachRequestId;
use App\Http\Middleware\AuthenticatePanelCookie;
use App\Http\Middleware\ResolveMerchantContext;
use App\Shared\Exceptions\UpstreamRejectedException;
use App\Shared\Exceptions\UpstreamServiceUnavailableException;
use App\Shared\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            AttachRequestId::class,
            AuthenticatePanelCookie::class,
        ]);
        $middleware->throttleApi();

        $middleware->alias([
            'merchant.context' => ResolveMerchantContext::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            if ($e instanceof UpstreamRejectedException) {
                return ApiResponse::error(
                    $e->errorCode,
                    $e->getMessage(),
                    $request,
                    $e->httpStatus,
                );
            }

            if ($e instanceof UpstreamServiceUnavailableException) {
                // Details stay in the logs. Clients only learn that the service is unavailable.
                return ApiResponse::error(
                    'UPSTREAM_UNAVAILABLE',
                    'An internal service is temporarily unavailable.',
                    $request,
                    503,
                );
            }

            if ($e instanceof ValidationException) {
                return ApiResponse::error(
                    'VALIDATION_ERROR',
                    'The given data was invalid.',
                    $request,
                    422,
                    $e->errors(),
                );
            }

            if ($e instanceof AuthenticationException) {
                return ApiResponse::error(
                    'UNAUTHENTICATED',
                    'Authentication is required.',
                    $request,
                    401,
                );
            }

            if ($e instanceof UnauthorizedException || $e instanceof AuthorizationException) {
                return ApiResponse::error(
                    'FORBIDDEN',
                    'You do not have permission to perform this action.',
                    $request,
                    403,
                );
            }

            if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
                return ApiResponse::error(
                    'NOT_FOUND',
                    'The requested resource was not found.',
                    $request,
                    404,
                );
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                $code = match ($status) {
                    401 => 'UNAUTHENTICATED',
                    403 => 'FORBIDDEN',
                    404 => 'NOT_FOUND',
                    405 => 'METHOD_NOT_ALLOWED',
                    429 => 'TOO_MANY_REQUESTS',
                    default => 'HTTP_ERROR',
                };

                return ApiResponse::error(
                    $code,
                    $e->getMessage() !== '' ? $e->getMessage() : 'Request failed.',
                    $request,
                    $status,
                );
            }

            return ApiResponse::error(
                'INTERNAL_ERROR',
                'An unexpected error occurred.',
                $request,
                500,
            );
        });
    })->create();

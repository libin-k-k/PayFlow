<?php

use App\Modules\Authentication\Presentation\Controllers\AuthController;
use App\Modules\Merchant\Presentation\Controllers\MerchantPortalController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', function () {
        return response()->json([
            'service' => 'laravel-core',
            'status' => 'ok',
            'timestamp' => now()->toIso8601String(),
        ]);
    });

    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware('auth:api')->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::prefix('merchant')->middleware('merchant.context')->group(function (): void {
            Route::get('/dashboard', [MerchantPortalController::class, 'dashboard'])
                ->middleware('permission:dashboard.view,api');
            Route::get('/profile', [MerchantPortalController::class, 'profile'])
                ->middleware('permission:dashboard.view,api');
            Route::patch('/profile', [MerchantPortalController::class, 'updateProfile'])
                ->middleware('permission:merchant.profile.update,api');
            Route::get('/payments', [MerchantPortalController::class, 'payments'])
                ->middleware('permission:payments.view,api');
            Route::get('/orders', [MerchantPortalController::class, 'orders'])
                ->middleware('permission:orders.view,api');
            Route::get('/settlements', [MerchantPortalController::class, 'settlements'])
                ->middleware('permission:settlements.view,api');
            Route::get('/api-keys', [MerchantPortalController::class, 'apiKeys'])
                ->middleware('permission:api_keys.view,api');
            Route::post('/api-keys', [MerchantPortalController::class, 'createApiKey'])
                ->middleware('permission:api_keys.create,api');
            Route::post('/api-keys/{id}/revoke', [MerchantPortalController::class, 'revokeApiKey'])
                ->middleware('permission:api_keys.revoke,api');
        });
    });
});

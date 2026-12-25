<?php

use App\Modules\Merchant\Presentation\Controllers\MerchantPortalController;
use App\Modules\Merchant\Presentation\Controllers\WebhookEndpointController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/dashboard', [MerchantPortalController::class, 'dashboard'])
        ->middleware('permission:dashboard.view,api');
    Route::get('/profile', [MerchantPortalController::class, 'profile'])
        ->middleware('permission:dashboard.view,api');
    Route::patch('/profile', [MerchantPortalController::class, 'updateProfile'])
        ->middleware('permission:merchant.profile.update,api');

    Route::prefix('api-keys')->group(function (): void {
        Route::get('/', [MerchantPortalController::class, 'apiKeys'])
            ->middleware('permission:api_keys.view,api');
        Route::post('/', [MerchantPortalController::class, 'createApiKey'])
            ->middleware('permission:api_keys.create,api');
        Route::post('/{id}/revoke', [MerchantPortalController::class, 'revokeApiKey'])
            ->middleware('permission:api_keys.revoke,api');
    });

    Route::prefix('webhook-endpoint')->group(function (): void {
        Route::get('/', [WebhookEndpointController::class, 'show'])
            ->middleware('permission:webhooks.view,api');
        Route::put('/', [WebhookEndpointController::class, 'upsert'])
            ->middleware('permission:webhooks.manage,api');
        Route::post('/rotate-secret', [WebhookEndpointController::class, 'rotateSecret'])
            ->middleware('permission:webhooks.manage,api');
    });
});

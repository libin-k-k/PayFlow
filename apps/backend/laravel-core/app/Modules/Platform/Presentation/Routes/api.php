<?php

use App\Modules\Platform\Presentation\Controllers\PlatformAdminController;
use Illuminate\Support\Facades\Route;

// Control panel endpoints. Each route is guarded by a platform.* permission.
// Super Admin passes every check through Gate::before in AppServiceProvider.
Route::prefix('admin')->middleware(['auth:api'])->group(function (): void {
    Route::get('/system-health', [PlatformAdminController::class, 'systemHealth'])
        ->middleware('permission:platform.providers.view,api');

    Route::get('/providers/status', [PlatformAdminController::class, 'providerStatus'])
        ->middleware('permission:platform.providers.view,api');
    Route::get('/providers/routing', [PlatformAdminController::class, 'routingPlan'])
        ->middleware('permission:platform.providers.view,api');

    Route::get('/webhooks/dlq', [PlatformAdminController::class, 'webhookDeadLetters'])
        ->middleware('permission:platform.webhooks.view,api');
    Route::post('/webhooks/dlq/{eventId}/replay', [PlatformAdminController::class, 'replayWebhook'])
        ->middleware('permission:platform.webhooks.manage,api');

    Route::post('/risk/evaluate', [PlatformAdminController::class, 'evaluateRisk'])
        ->middleware('permission:platform.risk.evaluate,api');

    Route::get('/merchants', [PlatformAdminController::class, 'merchants'])
        ->middleware('permission:platform.merchants.view,api');
    Route::patch('/merchants/{id}/status', [PlatformAdminController::class, 'updateMerchantStatus'])
        ->middleware('permission:platform.merchants.manage,api');

    Route::get('/payments', [PlatformAdminController::class, 'payments'])
        ->middleware('permission:platform.payments.view,api');

    Route::get('/audit-logs', [PlatformAdminController::class, 'auditLogs'])
        ->middleware('permission:platform.audit.view,api');

    Route::get('/kyc', [PlatformAdminController::class, 'kycMerchants'])
        ->middleware('permission:platform.kyc.view,api');
    Route::patch('/merchants/{id}/kyc', [PlatformAdminController::class, 'updateMerchantKyc'])
        ->middleware('permission:platform.kyc.manage,api');

    Route::get('/settlements', [PlatformAdminController::class, 'settlements'])
        ->middleware('permission:platform.settlements.view,api');

    Route::get('/reconciliation/runs', [PlatformAdminController::class, 'reconciliationRuns'])
        ->middleware('permission:platform.reconciliation.view,api');

    Route::get('/disputes', [PlatformAdminController::class, 'disputes'])
        ->middleware('permission:platform.disputes.view,api');
    Route::post('/disputes/{id}/resolve', [PlatformAdminController::class, 'resolveDispute'])
        ->middleware('permission:platform.disputes.manage,api');
});

<?php

use App\Modules\Merchant\Presentation\Controllers\MerchantPortalController;
use App\Modules\Settlements\Presentation\Controllers\SettlementController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/settlements')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/', [MerchantPortalController::class, 'settlements'])
        ->middleware('permission:settlements.view,api');
    Route::post('/batches', [SettlementController::class, 'createBatch'])
        ->middleware('permission:settlements.manage,api');
});

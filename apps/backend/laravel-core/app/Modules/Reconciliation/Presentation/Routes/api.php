<?php

use App\Modules\Reconciliation\Presentation\Controllers\ReconciliationController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/reconciliation')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/runs', [ReconciliationController::class, 'index'])
        ->middleware('permission:settlements.view,api');
    Route::post('/runs', [ReconciliationController::class, 'store'])
        ->middleware('permission:settlements.manage,api');
});

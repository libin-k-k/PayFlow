<?php

use App\Modules\Disputes\Presentation\Controllers\DisputeController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/disputes')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/', [DisputeController::class, 'index'])
        ->middleware('permission:disputes.manage,api');
    Route::post('/', [DisputeController::class, 'store'])
        ->middleware('permission:disputes.manage,api');
    Route::post('/{id}/resolve', [DisputeController::class, 'resolve'])
        ->middleware('permission:disputes.manage,api');
});

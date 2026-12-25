<?php

use App\Modules\Refunds\Presentation\Controllers\RefundController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/refunds')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/', [RefundController::class, 'index'])
        ->middleware('permission:payments.view,api');
    Route::post('/', [RefundController::class, 'store'])
        ->middleware('permission:refunds.create,api');
});

<?php

use App\Modules\Merchant\Presentation\Controllers\MerchantPortalController;
use App\Modules\Payments\Presentation\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/payments')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/', [MerchantPortalController::class, 'payments'])
        ->middleware('permission:payments.view,api');
    Route::post('/', [PaymentController::class, 'store'])
        ->middleware('permission:payments.create,api');
    Route::get('/{id}', [PaymentController::class, 'show'])
        ->middleware('permission:payments.view,api');
    Route::post('/{id}/transition', [PaymentController::class, 'transition'])
        ->middleware('permission:payments.manage,api');
});

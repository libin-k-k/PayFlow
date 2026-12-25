<?php

use App\Modules\Merchant\Presentation\Controllers\MerchantPortalController;
use App\Modules\Orders\Presentation\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/orders')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/', [MerchantPortalController::class, 'orders'])
        ->middleware('permission:orders.view,api');
    Route::post('/', [OrderController::class, 'store'])
        ->middleware('permission:orders.create,api');
    Route::get('/{id}', [OrderController::class, 'show'])
        ->middleware('permission:orders.view,api');
});

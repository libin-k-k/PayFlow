<?php

use App\Modules\Merchant\Presentation\Controllers\MerchantPortalController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/settlements')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/', [MerchantPortalController::class, 'settlements'])
        ->middleware('permission:settlements.view,api');
});

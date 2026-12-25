<?php

use App\Modules\Ledger\Presentation\Controllers\LedgerController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/ledger')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/balance', [LedgerController::class, 'balance'])
        ->middleware('permission:dashboard.view,api');
    Route::get('/entries', [LedgerController::class, 'entries'])
        ->middleware('permission:dashboard.view,api');
});

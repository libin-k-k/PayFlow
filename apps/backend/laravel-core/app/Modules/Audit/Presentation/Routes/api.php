<?php

use App\Modules\Audit\Presentation\Controllers\AuditController;
use Illuminate\Support\Facades\Route;

Route::prefix('merchant/audit-logs')->middleware(['auth:api', 'merchant.context'])->group(function (): void {
    Route::get('/', [AuditController::class, 'index'])
        ->middleware('permission:dashboard.view,api');
});

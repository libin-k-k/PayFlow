<?php

use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', function () {
        return response()->json([
            'service' => 'laravel-core',
            'status' => 'ok',
            'timestamp' => now()->toIso8601String(),
        ]);
    });
});

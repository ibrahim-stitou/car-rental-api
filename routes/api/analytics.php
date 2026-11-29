<?php

use App\Modules\Analytics\Controllers\AnalyticsController;
use Illuminate\Support\Facades\Route;

// Financial figures (cash, profitability): reserved to people allowed to see reports
Route::middleware(['auth:api', 'permission:view-reports'])->prefix('analytics')->group(function () {
    Route::get('/overview', [AnalyticsController::class, 'overview']);
    Route::get('/fleet', [AnalyticsController::class, 'fleet']);
    Route::get('/vehicles/{id}', [AnalyticsController::class, 'vehicle']);
});

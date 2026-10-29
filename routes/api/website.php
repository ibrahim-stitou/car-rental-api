<?php

use App\Http\Controllers\Api\PublicController;
use App\Modules\Website\Controllers\PublicWebsiteController;
use App\Modules\Website\Controllers\WebsiteController;
use Illuminate\Support\Facades\Route;

// ─── Public (no authentication required) ────────────────────────────────────
Route::prefix('public')->middleware('throttle:website-public')->group(function () {
    Route::get('/company',                                   [PublicController::class, 'company']);
    Route::get('/site',                                      [PublicWebsiteController::class, 'site']);
    Route::get('/vehicles',                                  [PublicWebsiteController::class, 'vehicles']);
    Route::get('/vehicles/{slug}',                           [PublicWebsiteController::class, 'vehicle']);
    Route::get('/vehicles/{slug}/quote',                     [PublicWebsiteController::class, 'quote']);
    Route::get('/agencies',                                  [PublicWebsiteController::class, 'agencies']);
    Route::get('/agencies/{slug}',                           [PublicWebsiteController::class, 'agency']);
    Route::get('/extras',                                    [PublicWebsiteController::class, 'extras']);
    Route::get('/reservation-requests/{token}',              [PublicWebsiteController::class, 'track']);

    Route::middleware('throttle:website-submit')->group(function () {
        Route::post('/reservation-requests',                 [PublicWebsiteController::class, 'submit']);
        Route::post('/reservation-requests/{token}/cancel',  [PublicWebsiteController::class, 'cancel']);
        // Legacy alias of /reservation-requests
        Route::post('/reservations',                         [PublicWebsiteController::class, 'submit']);
    });
});

// ─── Admin (authentication required) ────────────────────────────────────────
Route::middleware(['auth:api', 'permission:manage-website'])->prefix('website')->group(function () {
    Route::get('/stats',                                [WebsiteController::class, 'stats']);

    // Demandes de réservation publiques
    Route::get('/reservations',                         [WebsiteController::class, 'reservations']);
    Route::get('/reservations/{id}',                    [WebsiteController::class, 'showReservation']);
    Route::patch('/reservations/{id}/approve',          [WebsiteController::class, 'approveReservation']);
    Route::patch('/reservations/{id}/reject',           [WebsiteController::class, 'rejectReservation']);

    // Gestion des véhicules sur le site
    Route::get('/vehicles',                             [WebsiteController::class, 'vehicles']);
    Route::patch('/vehicles/{id}',                      [WebsiteController::class, 'updateVehicle']);
});

<?php

use App\Http\Controllers\Api\PublicController;
use App\Modules\Website\Controllers\PublicWebsiteController;
use App\Modules\Website\Controllers\WebReservationController;
use App\Modules\Website\Controllers\WebsiteCatalogController;
use App\Modules\Website\Controllers\WebsiteSettingsController;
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
Route::middleware('auth:api')->prefix('website')->group(function () {

    // Demandes de réservation du site (filtrées par agence de l'utilisateur)
    Route::middleware('permission:view-website-requests')->group(function () {
        Route::get('/requests',                             [WebReservationController::class, 'index']);
        Route::get('/requests/stats',                       [WebReservationController::class, 'stats']);
        Route::get('/requests/{id}',                        [WebReservationController::class, 'show']);
        Route::get('/requests/{id}/availability',           [WebReservationController::class, 'availability']);
        Route::get('/requests/{id}/client-matches',         [WebReservationController::class, 'clientMatches']);
    });

    Route::middleware('permission:handle-website-requests')->group(function () {
        Route::post('/requests/{id}/assign',                [WebReservationController::class, 'assign']);
        Route::post('/requests/{id}/events',                [WebReservationController::class, 'addEvent']);
        Route::post('/requests/{id}/reject',                [WebReservationController::class, 'reject']);
        // Also requires create-reservation, like the admin reservation form
        Route::post('/requests/{id}/convert',               [WebReservationController::class, 'convert'])->middleware('permission:create-reservation');
    });

    // Catalogue publié : véhicules, agences, photos, points de livraison
    Route::middleware('permission:manage-website-catalog')->group(function () {
        Route::get('/vehicles',                             [WebsiteCatalogController::class, 'vehicles']);
        Route::get('/vehicles/{id}',                        [WebsiteCatalogController::class, 'vehicle']);
        Route::patch('/vehicles/{id}',                      [WebsiteCatalogController::class, 'updateVehicle']);
        Route::post('/vehicles/{id}/publish',               [WebsiteCatalogController::class, 'publishVehicle']);
        Route::post('/vehicles/{id}/unpublish',             [WebsiteCatalogController::class, 'unpublishVehicle']);
        Route::post('/vehicles/{id}/copy-from/{sourceId}',  [WebsiteCatalogController::class, 'copyVehicle']);

        Route::get('/agencies',                             [WebsiteCatalogController::class, 'agencies']);
        Route::get('/agencies/{id}',                        [WebsiteCatalogController::class, 'agency']);
        Route::patch('/agencies/{id}',                      [WebsiteCatalogController::class, 'updateAgency']);
        Route::post('/agencies/{id}/publish',               [WebsiteCatalogController::class, 'publishAgency']);
        Route::post('/agencies/{id}/unpublish',             [WebsiteCatalogController::class, 'unpublishAgency']);
        Route::post('/agencies/{id}/pickup-points',         [WebsiteCatalogController::class, 'storePickupPoint']);
        Route::patch('/agencies/{id}/pickup-points/{pointId}', [WebsiteCatalogController::class, 'updatePickupPoint']);
        Route::delete('/agencies/{id}/pickup-points/{pointId}', [WebsiteCatalogController::class, 'destroyPickupPoint']);

        Route::post('/{type}/{id}/photos',                  [WebsiteCatalogController::class, 'uploadPhotos'])->whereIn('type', ['vehicles', 'agencies']);
        Route::put('/{type}/{id}/photos/order',             [WebsiteCatalogController::class, 'reorderPhotos'])->whereIn('type', ['vehicles', 'agencies']);
        Route::patch('/{type}/{id}/photos/{mediaId}',       [WebsiteCatalogController::class, 'updatePhoto'])->whereIn('type', ['vehicles', 'agencies'])->whereNumber('mediaId');
        Route::delete('/{type}/{id}/photos/{mediaId}',      [WebsiteCatalogController::class, 'deletePhoto'])->whereIn('type', ['vehicles', 'agencies'])->whereNumber('mediaId');
    });

    // Contenu, conditions de location, options
    Route::middleware('permission:manage-website-content')->group(function () {
        Route::get('/content',                              [WebsiteSettingsController::class, 'content']);
        Route::put('/content',                              [WebsiteSettingsController::class, 'updateContent']);
        Route::get('/conditions',                           [WebsiteSettingsController::class, 'conditions']);
        Route::put('/conditions',                           [WebsiteSettingsController::class, 'updateConditions']);
        Route::get('/extras',                               [WebsiteSettingsController::class, 'extras']);
        Route::post('/extras',                              [WebsiteSettingsController::class, 'storeExtra']);
        Route::patch('/extras/{id}',                        [WebsiteSettingsController::class, 'updateExtra']);
        Route::delete('/extras/{id}',                       [WebsiteSettingsController::class, 'destroyExtra']);
    });
});

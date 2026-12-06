<?php

use App\Modules\Booking\Http\Controllers\AppointmentController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MeController;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Scheduling\Http\Controllers\CalendarController;
use Illuminate\Support\Facades\Route;

/*
 * API (префікс /api, арх. 7). Помилки — application/problem+json (App\Platform\Http\ProblemRenderer).
 *
 * /api/v1 — API майстра (Android, Bearer-токен Sanctum з ability staff; хост api.example.ua, арх. 7.2):
 * - api.version — 426 для застарілих збірок (X-App-Version), раніше за автентифікацію;
 * - auth:sanctum + abilities:staff — лише токен майстра (клієнтський токен Mini App сюди не проходить, арх. 7.3);
 * - tenant.token — тенант із токена, активне членство й транзакція тенанта на весь запит (арх. 5.5).
 *
 * Публічний API /api/public/v1/{slug}/… додає задача 1.1.6.
 */

Route::prefix('v1')->middleware('api.version')->name('api.v1.')->group(function () {
    Route::post('auth/token', [AuthController::class, 'token'])
        ->middleware('throttle:'.IdentityServiceProvider::AUTH_TOKEN_LIMITER)
        ->name('auth.token');

    Route::middleware(['auth:sanctum', 'abilities:staff'])->group(function () {
        // Без tenant.token: вийти можна й тоді, коли членство вже вимкнено.
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::middleware('tenant.token')->group(function () {
            Route::get('me', MeController::class)->name('me');
            Route::get('appointments', [AppointmentController::class, 'index'])->name('appointments.index');
            Route::get('calendar', CalendarController::class)->name('calendar');
        });
    });
});

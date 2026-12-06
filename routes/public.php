<?php

use App\Modules\Booking\Http\Controllers\BookingPageController;
use Illuminate\Support\Facades\Route;

/*
 * Публічні сторінки клієнтів на example.ua (арх. 7.2, 11.3). Група middleware public (bootstrap/app.php):
 * без сесії, cookies і CSRF — HTML кешується на edge, тож не може містити нічого персонального.
 *
 * - tenant.slug — тенант за slug (tenant_id_by_slug()), транзакція тенанта на запит; невідомий slug — 404;
 * - cache.headers — після tenant.slug, тож 404 невідомого slug не кешується.
 *
 * Лендінг /{slug}, /{slug}/privacy, /b/{code} і /{slug}/tg додадуть задачі 1.3.x і 2.4.x.
 */

Route::get('{slug}/book', BookingPageController::class)
    // Формат slug (арх. 4.2, TenantSlug::PATTERN без якорів): інше — 404 без запиту до БД.
    ->where('slug', '[a-z0-9][a-z0-9-]{1,38}[a-z0-9]')
    ->middleware(['tenant.slug', 'cache.headers:public;s_maxage=3600'])
    ->name('public.booking');

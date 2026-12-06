<?php

use App\Modules\Booking\Http\Controllers\BookingPageController;
use App\Modules\Tenants\Http\Controllers\LandingPageController;
use App\Modules\Tenants\Http\Controllers\SitemapController;
use App\Modules\Tenants\Support\TenantSlug;
use App\Platform\Tenancy\Middleware\TenantFromSlug;
use Illuminate\Support\Facades\Route;

/*
 * Публічні сторінки клієнтів на example.ua (арх. 7.2, 11.3). Група middleware public (bootstrap/app.php):
 * без сесії, cookies і CSRF — HTML кешується на edge, тож не може містити нічого персонального.
 *
 * - tenant.slug:redirect — тенант за slug (tenant_id_by_slug()), транзакція тенанта на запит; невідомий slug — 404,
 *   старий (tenant_slug_history) — 301 на ту саму сторінку з поточним slug (задача 1.3.1);
 * - cache.headers — після tenant.slug, тож 404 невідомого slug і 301 не кешуються на рік.
 *
 * /{slug}/privacy, /b/{code} і /{slug}/tg додадуть задачі 1.3.x і 2.4.x.
 */

// Формат slug (арх. 4.2, TenantSlug): інше — 404 без запиту до БД.
$slug = TenantSlug::ROUTE_PATTERN;
$tenantPage = ['tenant.slug:'.TenantFromSlug::REDIRECT, 'cache.headers:public;s_maxage=3600'];

Route::get('sitemap.xml', SitemapController::class)
    ->middleware('cache.headers:public;s_maxage=3600')
    ->name('public.sitemap');

Route::get('{slug}', LandingPageController::class)
    ->where('slug', $slug)
    ->middleware($tenantPage)
    ->name('public.landing');

Route::get('{slug}/book', BookingPageController::class)
    ->where('slug', $slug)
    ->middleware($tenantPage)
    ->name('public.booking');

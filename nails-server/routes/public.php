<?php

use App\Modules\Booking\Http\Controllers\BookingPageController;
use App\Modules\Booking\Http\Controllers\ManagePageController;
use App\Modules\Booking\Support\ManageCode;
use App\Modules\Tenants\Http\Controllers\LandingPageController;
use App\Modules\Tenants\Http\Controllers\RobotsController;
use App\Modules\Tenants\Http\Controllers\SitemapController;
use App\Modules\Tenants\Support\TenantSlug;
use App\Platform\Http\RateLimits;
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
 * /b/{code} — керування записом за посиланням (задача 1.3.3, арх. 11.5): без slug, тенант і запис — за кодом
 * (tenant.manage_code) після ліміту 30/хв з IP (спільного з /api/public/v1/b/{code}*); secret.url — no-store,
 * Referrer-Policy: no-referrer і noindex на будь-якій відповіді, зокрема 404 і 429.
 *
 * Група public ставить Content-Security-Policy з хешами inline-коду на HTML-сторінки (задача 1.3.4, арх. 11.2).
 *
 * /{slug}/privacy і /{slug}/tg додадуть задачі 1.3.x і 2.4.x.
 */

// Формат slug (арх. 4.2, TenantSlug): інше — 404 без запиту до БД.
$slug = TenantSlug::ROUTE_PATTERN;
$tenantPage = ['tenant.slug:'.TenantFromSlug::REDIRECT, 'cache.headers:public;s_maxage=3600'];

Route::get('sitemap.xml', SitemapController::class)
    ->middleware('cache.headers:public;s_maxage=3600')
    ->name('public.sitemap');

// robots.txt з картою сайту на домені PUBLIC_BASE_URL (задача 1.3.4).
Route::get('robots.txt', RobotsController::class)
    ->middleware('cache.headers:public;s_maxage=86400')
    ->name('public.robots');

Route::get('b/{code}', ManagePageController::class)
    ->where('code', ManageCode::ROUTE_PATTERN)
    ->middleware(['secret.url', 'throttle:'.RateLimits::PUBLIC_MANAGE, 'tenant.manage_code'])
    ->name('public.manage');

Route::get('{slug}', LandingPageController::class)
    ->where('slug', $slug)
    ->middleware($tenantPage)
    ->name('public.landing');

Route::get('{slug}/book', BookingPageController::class)
    ->where('slug', $slug)
    ->middleware($tenantPage)
    ->name('public.booking');

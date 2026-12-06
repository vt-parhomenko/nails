<?php

namespace App\Platform\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Іменовані ліміти публічного API (арх. 7.10; RateLimiter на кеші за замовчуванням — redis-cache).
 * Значення — config/api.php, public. Решту ліміту арх. 7.10 (на телефон, 300/хв на токен майстра) додає 1.2.7;
 * ліміт входу майстра — IdentityServiceProvider.
 *
 * IP — $request->ip(): Caddy бере його з Cf-Connecting-Ip і передає одним X-Forwarded-For (deploy/Caddyfile).
 */
final class RateLimits
{
    /** GET доступності й тексту згоди: на IP і тенант (slug). */
    public const string PUBLIC_READS = 'public-reads';

    /** POST запису: на IP. */
    public const string PUBLIC_BOOKINGS = 'public-bookings';

    public static function register(): void
    {
        RateLimiter::for(self::PUBLIC_READS, fn (Request $request): Limit => Limit::perMinute(
            (int) config('api.public.reads_per_minute', 60),
        )->by($request->ip().'|'.self::slug($request)));

        RateLimiter::for(self::PUBLIC_BOOKINGS, fn (Request $request): Limit => Limit::perMinutes(
            (int) config('api.public.bookings_window_minutes', 10),
            (int) config('api.public.bookings_per_window', 5),
        )->by((string) $request->ip()));
    }

    private static function slug(Request $request): string
    {
        $slug = $request->route('slug');

        return is_string($slug) ? $slug : '';
    }
}

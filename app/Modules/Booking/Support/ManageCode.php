<?php

namespace App\Modules\Booking\Support;

use Illuminate\Support\Str;

/**
 * Код посилання керування записом /b/{code} (арх. 4.6, 11.5, 15.4): 12 випадкових символів [A-Za-z0-9] (≈ 71 біт).
 * У БД — лише SHA-256 (appointments.manage_code_hash); діє до кінця візиту + 7 днів.
 * Пошук за кодом — appointment_by_manage_code() (DatabaseManageCodeResolver), сторінка й дії — задача 1.3.3.
 */
final class ManageCode
{
    public const int LENGTH = 12;

    public const int VALID_DAYS_AFTER_VISIT = 7;

    /** Шаблон параметра {code} маршрутів /b/{code}: інше — 404 без звернення до БД. */
    public const string ROUTE_PATTERN = '[A-Za-z0-9]{12}';

    public static function generate(): string
    {
        // Str::random бере random_bytes і лишає лише [A-Za-z0-9].
        return Str::random(self::LENGTH);
    }

    /** Чи схожий рядок на код: інше до БД не доходить. */
    public static function isValid(string $code): bool
    {
        return preg_match('/^'.self::ROUTE_PATTERN.'$/D', $code) === 1;
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    public static function url(string $code): string
    {
        return rtrim((string) config('app.public_url'), '/').'/b/'.$code;
    }
}

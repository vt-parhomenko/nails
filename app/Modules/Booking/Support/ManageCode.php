<?php

namespace App\Modules\Booking\Support;

use Illuminate\Support\Str;

/**
 * Код посилання керування записом /b/{code} (арх. 4.6, 11.5, 15.4): 12 випадкових символів [A-Za-z0-9] (≈ 71 біт).
 * У БД — лише SHA-256 (appointments.manage_code_hash); діє до кінця візиту + 7 днів.
 * Сторінка й пошук за кодом (appointment_by_manage_code()) — задача 1.3.3.
 */
final class ManageCode
{
    public const int LENGTH = 12;

    public const int VALID_DAYS_AFTER_VISIT = 7;

    public static function generate(): string
    {
        // Str::random бере random_bytes і лишає лише [A-Za-z0-9].
        return Str::random(self::LENGTH);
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

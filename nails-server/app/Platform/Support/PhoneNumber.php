<?php

namespace App\Platform\Support;

use Propaganistas\LaravelPhone\PhoneNumber as LibPhoneNumber;
use Throwable;

/**
 * Телефони в E.164 (арх. 3.2, 4.0): нормалізація українських мобільних номерів і маскування для журналів.
 *
 * Правило те саме, що й у валідації phone:UA,mobile (propaganistas/laravel-phone на libphonenumber): номер
 * дійсний, належить Україні й є мобільним. Приймає типові записи: «+380 67 123 45 67», «0671234567», «380671234567».
 */
final class PhoneNumber
{
    /**
     * E.164 («+380671234567») або null, якщо це не український мобільний номер.
     */
    public static function normalizeUaMobile(string $raw): ?string
    {
        $raw = trim($raw);

        if ($raw === '' || strlen($raw) > 32) {
            return null;
        }

        try {
            $phone = new LibPhoneNumber($raw, 'UA');

            if (! $phone->isValid() || ! $phone->isOfCountry('UA') || ! $phone->isOfType('mobile')) {
                return null;
            }

            return $phone->formatE164();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * E.164 будь-якого дійсного українського номера — мобільного чи стаціонарного (публічний телефон майстра чи студії,
     * арх. 7.4) — або null.
     */
    public static function normalizeUa(string $raw): ?string
    {
        $raw = trim($raw);

        if ($raw === '' || strlen($raw) > 32) {
            return null;
        }

        try {
            $phone = new LibPhoneNumber($raw, 'UA');

            return $phone->isValid() && $phone->isOfCountry('UA') ? $phone->formatE164() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Номер для показу людям (публічні контакти майстра): «+380 67 123 4567». Те, що не розбирається як номер,
     * повертається як є.
     */
    public static function formatInternational(string $phone): string
    {
        try {
            return (new LibPhoneNumber($phone, 'UA'))->formatInternational();
        } catch (Throwable) {
            return $phone;
        }
    }

    /**
     * Маска для журналів (арх. 14.5): код країни й останні 4 цифри, решта — зірочки: «+380*****4567».
     * Український мобільний у будь-якому записі спершу нормалізується; рядок, що не схожий на номер,
     * маскується повністю.
     */
    public static function mask(string $phone): string
    {
        $digits = preg_replace('/\D/', '', self::normalizeUaMobile($phone) ?? $phone) ?? '';

        if (strlen($digits) < 8) {
            return str_repeat('*', max(strlen($phone), 4));
        }

        $countryLength = str_starts_with($digits, '380') ? 3 : min(3, strlen($digits) - 7);
        $country = substr($digits, 0, $countryLength);
        $last = substr($digits, -4);

        return '+'.$country.str_repeat('*', strlen($digits) - $countryLength - 4).$last;
    }
}

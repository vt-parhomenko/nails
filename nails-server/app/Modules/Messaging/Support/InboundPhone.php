<?php

namespace App\Modules\Messaging\Support;

use App\Platform\Support\PhoneNumber;

/**
 * Номер з контакту каналу в E.164 (арх. 4.5): Telegram дає цифри без «+» («380671234567»). Український номер
 * нормалізується за libphonenumber, іноземний — лише за формою E.164; інше — null (номера немає).
 */
final class InboundPhone
{
    public static function e164(string $raw): ?string
    {
        $ua = PhoneNumber::normalizeUa($raw);

        if ($ua !== null) {
            return $ua;
        }

        $digits = preg_replace('/[\s\-()]/', '', trim($raw)) ?? '';
        $candidate = str_starts_with($digits, '+') ? $digits : '+'.$digits;

        return preg_match('/^\+[1-9][0-9]{7,14}$/D', $candidate) === 1 ? $candidate : null;
    }
}

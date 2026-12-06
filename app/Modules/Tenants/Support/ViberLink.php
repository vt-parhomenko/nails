<?php

namespace App\Modules\Tenants\Support;

use App\Platform\Support\PhoneNumber;

/**
 * Посилання Viber для tenants.contacts.viber_url (арх. 7.4):
 * - посилання, яке майстер скопіював у Viber: `viber://…` або `https://…`, до 255 символів, без пробілів —
 *   зберігається як є; існування профілю сервер не перевіряє;
 * - український мобільний номер у будь-якому записі — `viber://chat?number=%2B380…` (формат deep link — [П], арх. 19).
 * Інші схеми (http://, javascript: тощо) відхилено: значення потрапляє в href на лендінгу й у «Поділитись».
 */
final class ViberLink
{
    public const int MAX_LENGTH = 255;

    /** Символи, з яких складається номер телефону в довільному записі. */
    private const string PHONE_LIKE = '/^\+?[\d\s()\-]{7,}$/D';

    public static function fromInput(string $input): ?string
    {
        $value = trim($input);

        if ($value === '' || strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        if (preg_match(self::PHONE_LIKE, $value) === 1) {
            $phone = PhoneNumber::normalizeUaMobile($value);

            return $phone === null ? null : self::forPhone($phone);
        }

        if (preg_match('/\s/u', $value) === 1) {
            return null;
        }

        if (preg_match('#^viber://[^/\s]\S*$#i', $value) === 1) {
            return $value;
        }

        if (preg_match('#^https://#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false
            && is_string(parse_url($value, PHP_URL_HOST))) {
            return $value;
        }

        return null;
    }

    /**
     * Deep link на чат із номером у E.164 («+380671234567»).
     */
    public static function forPhone(string $e164): string
    {
        return 'viber://chat?number='.rawurlencode($e164);
    }
}

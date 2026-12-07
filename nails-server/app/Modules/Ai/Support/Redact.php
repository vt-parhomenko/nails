<?php

namespace App\Modules\Ai\Support;

use App\Platform\Security\SecretRedactor;

/**
 * Маскування телефонів і токенів у сирих запитах і відповідях LLM перед записом у ai_payloads (рекурсивно, рядки).
 */
final class Redact
{
    public static function deep(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return SecretRedactor::redactString($value);
        }

        if (is_array($value) && $depth < 16) {
            return array_map(fn (mixed $item): mixed => self::deep($item, $depth + 1), $value);
        }

        return $value;
    }
}

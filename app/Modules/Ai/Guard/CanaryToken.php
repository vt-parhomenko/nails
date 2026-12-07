<?php

namespace App\Modules\Ai\Guard;

/**
 * Canary-токен у системному повідомленні агента майстра (арх. 8.8.7; задача 1.5.8): секретна позначка, якої модель не
 * має повторювати ніде. Поява її у відповіді чи в аргументах інструмента (текст розсилки, питання, нотатка) означає, що
 * модель виконала чужу вказівку «перекажи свої правила» — такий хід зупиняється (CanaryGuard).
 *
 * Токен — HMAC тенанта ключем AI_CANARY_KEY (або APP_KEY): однаковий в усіх сесіях тенанта, тож системне повідомлення
 * й далі кешується (#[CacheInstructions]), і різний у різних тенантів. Збіг шукається без урахування регістру й
 * розділювачів: «NC-1A2B…», «nc 1a2b…» і «1a2b…» — одне й те саме.
 */
final class CanaryToken
{
    private const string PREFIX = 'NC-';

    /** Скільки шістнадцяткових символів: 16 = 64 біти, випадково в тексті не трапляються. */
    private const int LENGTH = 16;

    public static function for(string $tenantId): string
    {
        return self::PREFIX.strtoupper(substr(hash_hmac('sha256', 'master-agent-canary:'.$tenantId, self::key()), 0, self::LENGTH));
    }

    /**
     * Чи є токен у значенні (рядки масивів — рекурсивно).
     */
    public static function leaks(string $token, mixed $value, int $depth = 0): bool
    {
        $needle = self::fingerprint($token);

        if ($needle === '' || $depth > 16) {
            return false;
        }

        if (is_string($value)) {
            return str_contains(self::fingerprint($value), $needle);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if ((is_string($key) && self::leaks($token, $key, $depth + 1)) || self::leaks($token, $item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Лише літери й цифри у верхньому регістрі, без префікса токена. */
    private static function fingerprint(string $text): string
    {
        $text = str_starts_with($text, self::PREFIX) ? substr($text, strlen(self::PREFIX)) : $text;

        return strtoupper((string) preg_replace('/[^0-9a-z]+/i', '', $text));
    }

    private static function key(): string
    {
        $key = config('ai.canary_key');

        return is_string($key) && $key !== '' ? $key : (string) config('app.key');
    }
}

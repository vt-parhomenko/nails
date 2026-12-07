<?php

namespace App\Modules\Ai\Plan;

/**
 * Текст розсилки агента (draft_broadcast, арх. 8.5.3): плейсхолдери {ім'я}, {дата}, {час}, {посилання}, жодних сторонніх
 * посилань (посилання — лише сторінка запису тенанта через {посилання}), SMS — до 134 символів (2 сегменти кирилицею).
 */
final class BroadcastText
{
    public const int SMS_MAX = 134;

    public const int TEXT_MAX = 1000;

    private const array PLACEHOLDERS = ['name' => "ім'я", 'date' => 'дата', 'time' => 'час', 'link' => 'посилання'];

    /**
     * Помилка тексту (код) або null: невідомий плейсхолдер, стороннє посилання, задовгий текст.
     */
    public static function problem(string $text, int $max): ?string
    {
        if (trim($text) === '') {
            return 'empty_text';
        }

        if (mb_strlen($text) > $max) {
            return 'too_long';
        }

        preg_match_all('/\{([^{}]{0,30})\}/u', $text, $matches);

        foreach ($matches[1] as $name) {
            if (! in_array(self::canonical($name), self::PLACEHOLDERS, true)) {
                return 'unknown_placeholder';
            }
        }

        $withoutPlaceholders = (string) preg_replace('/\{[^{}]{0,30}\}/u', ' ', $text);

        if (preg_match('~(https?://|www\.|\b[a-z0-9-]+\.(ua|com|net|org|me|ly|io|link|site|info|biz)\b|t\.me/)~iu', $withoutPlaceholders) === 1) {
            return 'foreign_link';
        }

        return null;
    }

    public static function personalize(string $text, string $name, string $date, string $time, ?string $link): string
    {
        $result = (string) preg_replace_callback('/\{([^{}]{0,30})\}/u', static fn (array $m): string => match (self::canonical($m[1])) {
            self::PLACEHOLDERS['name'] => $name,
            self::PLACEHOLDERS['date'] => $date,
            self::PLACEHOLDERS['time'] => $time,
            self::PLACEHOLDERS['link'] => $link ?? '',
            default => $m[0],
        }, $text);

        return trim((string) preg_replace('/[ \t]{2,}/u', ' ', $result));
    }

    public static function hasLink(string $text): bool
    {
        return preg_match_all('/\{([^{}]{0,30})\}/u', $text, $matches) > 0
            && in_array(self::PLACEHOLDERS['link'], array_map(self::canonical(...), $matches[1]), true);
    }

    private static function canonical(string $name): string
    {
        return mb_strtolower(str_replace(['ʼ', '’', '`', '"'], "'", trim($name)));
    }
}

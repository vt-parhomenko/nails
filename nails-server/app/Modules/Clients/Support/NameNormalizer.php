<?php

namespace App\Modules\Clients\Support;

/**
 * Нормалізація імен для пошуку клієнтів (арх. 8.5.5, задача 1.2.6): нижній регістр, ё і є → е, апострофи (ʼ ’ ' `)
 * прибрано, пробіли стиснуто. Та сама нормалізація, що й у згенерованій колонці clients.search_name
 * (translate(lower(display_name), 'ёєʼ’''`', 'ее')) і в довіднику name_variants, тож «Лєна» знаходить «Лена».
 */
final class NameNormalizer
{
    /** Найдовше слово запиту, яке має сенс шукати. */
    public const int TOKEN_MAX = 30;

    public static function normalize(string $value): string
    {
        $value = strtr(mb_strtolower($value, 'UTF-8'), ['ё' => 'е', 'є' => 'е', 'ʼ' => '', '’' => '', "'" => '', '`' => '']);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Слова запиту з літер (і дефіса всередині), у нормалізованому вигляді, без повторів.
     *
     * @return list<string>
     */
    public static function tokens(string $query): array
    {
        preg_match_all('/\p{L}+(?:-\p{L}+)*/u', self::normalize($query), $matches);

        $tokens = [];

        foreach ($matches[0] as $token) {
            if (mb_strlen($token) <= self::TOKEN_MAX) {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }
}

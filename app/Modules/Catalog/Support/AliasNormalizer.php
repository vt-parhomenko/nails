<?php

namespace App\Modules\Catalog\Support;

use Illuminate\Validation\ValidationException;

/**
 * Нормалізація розмовних назв послуг (service_aliases.alias_normalized, арх. 4.3) за тими самими правилами, що й
 * синоніми довідника (арх. 4.3.1): нижній регістр, пробіли на краях прибрано, всередині — по одному, апостроф —
 * ASCII «'». Так «Гель-Лак», « гель-лак » і «гель-лак» — одна назва, а «пʼятка» й «п'ятка» — одне слово.
 */
final class AliasNormalizer
{
    /** Найдовша назва після нормалізації (CHECK service_aliases_alias_format). */
    public const int MAX_LENGTH = 60;

    public static function normalize(string $alias): string
    {
        $alias = str_replace(['’', 'ʼ', '‘', '`', '´'], "'", $alias);
        $alias = preg_replace('/\s+/u', ' ', $alias) ?? $alias;

        return mb_strtolower(trim($alias));
    }

    /**
     * Нормалізовані назви без порожніх і повторів, у порядку першої появи.
     *
     * @param  list<string>  $aliases
     * @return list<string>
     */
    public static function normalizeAll(array $aliases): array
    {
        $result = [];

        foreach ($aliases as $alias) {
            $normalized = self::normalize($alias);

            if ($normalized !== '' && ! in_array($normalized, $result, true)) {
                $result[] = $normalized;
            }
        }

        return $result;
    }

    /**
     * Нормалізовані назви за порядком байтів (sort SORT_STRING), кожна не довша за MAX_LENGTH.
     *
     * @param  list<string>  $aliases
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function validated(array $aliases, string $field = 'aliases'): array
    {
        $result = self::normalizeAll($aliases);

        foreach ($result as $alias) {
            if (mb_strlen($alias) > self::MAX_LENGTH) {
                throw ValidationException::withMessages([$field => __('catalog.alias_too_long', ['max' => self::MAX_LENGTH])]);
            }
        }

        sort($result, SORT_STRING);

        return $result;
    }
}

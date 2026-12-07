<?php

namespace App\Modules\Ai\Bench;

/**
 * Метрики бенчу STT (арх. 8.10): помилки сутностей (основна метрика: ім'я, дата, час, послуга — те, від чого залежить
 * план агента), WER і CER.
 *
 * - WER/CER — відстань Левенштейна за словами / символами між нормалізованими еталоном і розпізнаним текстом, поділена
 *   на довжину еталона. Нормалізація: нижній регістр, ё → е, без апострофів, розділові знаки й дефіси — пробіл (тож
 *   «гель-лак» = «гель лак»), цифри лишаються як є («15» ≠ «п'ятнадцяту» — для чисел є сутності з accept).
 * - Сутність розпізнано, якщо будь-який її варіант (text або accept) після вільнішої нормалізації (ще є → е, ы → и,
 *   э → е: суржикове «Лєну» = «Лену») стоїть у розпізнаному тексті поспіль цілими словами.
 */
final class SttMetrics
{
    public static function normalize(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['ё' => 'е', 'ʼ' => '', '’' => '', '‘' => '', "'" => '', '`' => '']);

        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)));
    }

    /** Вільніша нормалізація для сутностей: суржикові й російські літери, що звучать майже однаково. */
    public static function loose(string $text): string
    {
        return strtr(self::normalize($text), ['є' => 'е', 'ы' => 'и', 'э' => 'е']);
    }

    /**
     * @return list<string>
     */
    public static function words(string $normalized): array
    {
        return $normalized === '' ? [] : explode(' ', $normalized);
    }

    /**
     * Помилки й довжина еталона за словами.
     *
     * @return array{edits: int, length: int}
     */
    public static function wordErrors(string $reference, string $hypothesis): array
    {
        $ref = self::words(self::normalize($reference));

        return ['edits' => self::distance($ref, self::words(self::normalize($hypothesis))), 'length' => count($ref)];
    }

    /**
     * Помилки й довжина еталона за символами (пробіли між словами рахуються).
     *
     * @return array{edits: int, length: int}
     */
    public static function charErrors(string $reference, string $hypothesis): array
    {
        $ref = mb_str_split(self::normalize($reference));

        return ['edits' => self::distance($ref, mb_str_split(self::normalize($hypothesis))), 'length' => count($ref)];
    }

    /**
     * @param  list<string>  $variants  text і accept сутності
     */
    public static function entityFound(array $variants, string $hypothesis): bool
    {
        $words = self::words(self::loose($hypothesis));

        foreach ($variants as $variant) {
            $needle = self::words(self::loose($variant));

            if ($needle !== [] && self::contains($words, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Перцентиль методом найближчого рангу.
     *
     * @param  list<int>  $values
     */
    public static function percentile(array $values, int $percent): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $rank = (int) ceil($percent / 100 * count($values));

        return $values[max(0, min(count($values) - 1, $rank - 1))];
    }

    /**
     * @param  list<string>  $haystack
     * @param  list<string>  $needle
     */
    private static function contains(array $haystack, array $needle): bool
    {
        $length = count($needle);

        for ($i = 0, $last = count($haystack) - $length; $i <= $last; $i++) {
            if (array_slice($haystack, $i, $length) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Відстань Левенштейна між послідовностями (два рядки таблиці).
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function distance(array $a, array $b): int
    {
        $previous = range(0, count($b));

        foreach ($a as $i => $x) {
            $current = [$i + 1];

            foreach ($b as $j => $y) {
                $current[] = min($previous[$j + 1] + 1, $current[$j] + 1, $previous[$j] + ($x === $y ? 0 : 1));
            }

            $previous = $current;
        }

        return $previous[count($b)];
    }
}

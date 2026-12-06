<?php

namespace App\Modules\Billing\Support;

use InvalidArgumentException;

/**
 * Точні десяткові рядки → цілі числа з фіксованим масштабом, без float (арх. 8.9: «цілі числа, без float»).
 *
 * Долари ліміту ('0.05') → мікродолари (масштаб 6), ціни OpenRouter за токен ('0.0000000833333333333333') → пікодолари
 * (масштаб 12), націнка ('1.5') → тисячні (масштаб 3). Зайві знаки відкидаються або, для оцінок витрат, округлюються
 * вгору: оцінка найгіршого випадку не має бути меншою за справжню ціну.
 */
final class Decimal
{
    private const string PATTERN = '/^(0|[1-9]\d{0,17})(?:\.(\d{1,40}))?$/';

    /** Невід'ємне десяткове число без знака й експоненти (до 18 цифр цілої частини). */
    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    /**
     * $value × 10^$scale як ціле. $roundUp — округлити вгору, якщо відкинуто ненульові знаки.
     *
     * @throws InvalidArgumentException неприпустимий рядок або переповнення
     */
    public static function scaled(string $value, int $scale, bool $roundUp = false): int
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            throw new InvalidArgumentException("Not a non-negative decimal: [{$value}].");
        }

        $fraction = $m[2] ?? '';
        $kept = str_pad(substr($fraction, 0, $scale), $scale, '0');
        $dropped = substr($fraction, $scale);
        $digits = ltrim($m[1].$kept, '0');

        if (strlen($digits) > 18) {
            throw new InvalidArgumentException("Decimal [{$value}] overflows at scale {$scale}.");
        }

        $result = (int) ($digits === '' ? '0' : $digits);

        if ($roundUp && trim($dropped, '0') !== '') {
            $result++;
        }

        return $result;
    }

    /** Ціле з масштабом $scale → десятковий рядок без зайвих нулів ('50000', 6 → '0.05'). */
    public static function format(int $scaled, int $scale): string
    {
        $negative = $scaled < 0;
        $digits = str_pad((string) abs($scaled), $scale + 1, '0', STR_PAD_LEFT);
        $integer = substr($digits, 0, -$scale) ?: '0';
        $fraction = rtrim(substr($digits, -$scale), '0');

        return ($negative ? '-' : '').$integer.($fraction === '' ? '' : '.'.$fraction);
    }

    /** Число з JSON (float курсу НБУ чи рядок ціни OpenRouter) → десятковий рядок або null, якщо це не невід'ємне число. */
    public static function fromJson(mixed $value): ?string
    {
        if (is_int($value) && $value >= 0) {
            return (string) $value;
        }

        if (is_float($value) && is_finite($value) && $value >= 0) {
            $value = rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
        }

        return is_string($value) && self::isValid($value) ? $value : null;
    }

    /**
     * Найбільше з невід'ємних десяткових рядків (точно, без float).
     *
     * @param  non-empty-list<string>  $values
     */
    public static function max(array $values): string
    {
        $max = $values[0];

        foreach ($values as $value) {
            if (self::compare($value, $max) > 0) {
                $max = $value;
            }
        }

        return $max;
    }

    /** Порівняння невід'ємних десяткових рядків: −1, 0 або 1. */
    public static function compare(string $a, string $b): int
    {
        [$ai, $af] = array_pad(explode('.', $a, 2), 2, '');
        [$bi, $bf] = array_pad(explode('.', $b, 2), 2, '');
        $ai = ltrim($ai, '0');
        $bi = ltrim($bi, '0');

        if (strlen($ai) !== strlen($bi)) {
            return strlen($ai) <=> strlen($bi);
        }

        $width = max(strlen($af), strlen($bf));

        return strcmp($ai.str_pad($af, $width, '0'), $bi.str_pad($bf, $width, '0')) <=> 0;
    }
}

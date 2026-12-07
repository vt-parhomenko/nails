<?php

namespace App\Modules\Ai\Support;

/**
 * Долари з JSON OpenRouter (usage.cost, total_cost, usage ключа — JSON-числа: 0.0012, 7.5e-6) → цілі мікродолари з
 * округленням угору, без float-арифметики: число переводиться в найкоротший точний рядок (json_encode) і далі в bcmath.
 */
final class UsdMicros
{
    public static function fromJson(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value * 1_000_000 : null;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }

            $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }

        if (! is_string($value) || preg_match('/^(\d+)(?:\.(\d+))?(?:[eE]([-+]?\d+))?$/', $value, $m) !== 1) {
            return null;
        }

        $fraction = $m[2] ?? '';
        $digits = self::numeric(ltrim($m[1].$fraction, '0'));
        // значення × 10⁶ = digits × 10^(-scale)
        $scale = strlen($fraction) - (int) ($m[3] ?? 0) - 6;

        if ($scale <= 0) {
            return (int) bcmul($digits, bcpow('10', (string) -$scale));
        }

        $divisor = bcpow('10', (string) $scale);
        $micros = bcdiv($digits, $divisor, 0);

        return (int) (bccomp(bcmod($digits, $divisor), '0') === 1 ? bcadd($micros, '1') : $micros);
    }

    /**
     * Рядок для bcmath: десяткове число як є, інакше «0».
     *
     * @return numeric-string
     */
    public static function numeric(?string $value): string
    {
        return $value !== null && is_numeric($value) ? $value : '0';
    }

    /** Десятковий рядок доларів ('1.5', '0.05') → мікродолари, угору; null — не число. */
    public static function fromDecimal(string $value): ?int
    {
        return self::fromJson(trim($value));
    }

    /** Мікродолари → доларове JSON-число для Management API (точно, до 6 знаків). */
    public static function toUsd(int $micros): float
    {
        return (float) bcdiv((string) $micros, '1000000', 6);
    }

    /** Мікродолари → десятковий рядок доларів з 6 знаками («0.000367»), без float. */
    public static function toDecimal(int $micros): string
    {
        return bcdiv((string) $micros, '1000000', 6);
    }
}

<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Enums\CreditState;

/**
 * Арифметика кредитів (арх. 8.9): 1 кредит = 1 мікродолар собівартості × markup. Усе в цілих числах; кредити за виклик
 * округлюються вгору, тож дрібний виклик не буває безкоштовним.
 */
final class CreditMath
{
    public const int MICROS_PER_USD = 1_000_000;

    /** Стан `low` — залишок не більше 20 %, `critical` — не більше 5 % (GET /usage, арх. 8.11). */
    public const int LOW_PERCENT = 20;

    public const int CRITICAL_PERCENT = 5;

    /** Кредити за собівартість $micros із націнкою в тисячних ($markupMilli = 1000 — без націнки). */
    public static function credits(int $micros, int $markupMilli): int
    {
        return $micros <= 0 ? 0 : intdiv($micros * $markupMilli + 999, 1000);
    }

    /** Націнка з numeric(6,3) ('1.000', '1.5') у тисячних. */
    public static function markupMilli(string $markup): int
    {
        return Decimal::scaled($markup, 3);
    }

    /** Долари ('10', '0.05') → мікродолари. */
    public static function usdToMicros(string $usd): int
    {
        return Decimal::scaled($usd, 6);
    }

    /** Мікродолари → '$0.050000' для звітів оператора. */
    public static function formatUsd(int $micros): string
    {
        $sign = $micros < 0 ? '-' : '';
        $micros = abs($micros);

        return sprintf('%s$%d.%06d', $sign, intdiv($micros, self::MICROS_PER_USD), $micros % self::MICROS_PER_USD);
    }

    /**
     * Залишок у відсотках для застосунку (арх. 8.9: (granted − spent) / granted): униз до цілого, але 0 % — лише коли
     * кредитів справді немає (решта крихти показується як 1 %), і не більше 100 %.
     */
    public static function remainingPercent(int $granted, int $spent): int
    {
        $remaining = $granted - $spent;

        if ($granted <= 0 || $remaining <= 0) {
            return 0;
        }

        return max(1, min(100, intdiv($remaining * 100, $granted)));
    }

    /** Частка $part від $granted у відсотках, округлена до цілого (звіт майстру). */
    public static function sharePercent(int $part, int $granted): int
    {
        if ($granted <= 0 || $part <= 0) {
            return 0;
        }

        return intdiv($part * 200 + $granted, $granted * 2);
    }

    public static function state(int $granted, int $spent): CreditState
    {
        $remaining = $granted - $spent;

        return match (true) {
            $granted <= 0 || $remaining <= 0 => CreditState::Exhausted,
            self::critical($granted, $spent) => CreditState::Critical,
            $remaining * 100 <= self::LOW_PERCENT * $granted => CreditState::Low,
            default => CreditState::Ok,
        };
    }

    /**
     * Залишку $total − $used не більше 5 % від $total (критична зона, і без обсягу теж). Відмова перевірки через брак
     * кредитів у цій зоні — вичерпання (крихти не вистачає на виклик), вище — завелика оцінка (арх. 8.11).
     */
    public static function critical(int $total, int $used): bool
    {
        return $total <= 0 || ($total - $used) * 100 <= self::CRITICAL_PERCENT * $total;
    }

    /**
     * Найглибший пройдений поріг залишку (config billing.alerts.staff_remaining_percent, напр. [20, 5, 0]) або null:
     * залишок 15 % → 20, 3 % → 5, 0 і менше → 0. Порівняння точне, без округлення відсотка. Без обсягу (granted = 0)
     * кредитів немає — найглибший поріг.
     *
     * @param  list<int>  $thresholds
     */
    public static function remainingLevel(int $granted, int $spent, array $thresholds): ?int
    {
        $remaining = $granted - $spent;
        $crossed = array_filter($thresholds, fn (int $threshold): bool => $granted <= 0
            || ($threshold === 0 ? $remaining <= 0 : $remaining * 100 <= $threshold * $granted));

        return $crossed === [] ? null : min($crossed);
    }

    /**
     * Найвищий пройдений поріг використання (config billing.alerts.owner_used_percent, напр. [80, 95, 100]) або null.
     * Без обсягу (granted = 0) — найвищий поріг.
     *
     * @param  list<int>  $thresholds
     */
    public static function usedLevel(int $granted, int $spent, array $thresholds): ?int
    {
        $crossed = array_filter($thresholds, fn (int $threshold): bool => $granted <= 0 || $spent * 100 >= $threshold * $granted);

        return $crossed === [] ? null : max($crossed);
    }
}

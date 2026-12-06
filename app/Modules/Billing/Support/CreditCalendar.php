<?php

namespace App\Modules\Billing\Support;

use Carbon\CarbonImmutable;

/**
 * Період і доба обліку (арх. 8.9): календарний місяць і день за Києвом (config billing.timezone), однакові для всіх
 * тенантів. Період зберігається датою першого числа (credit_balances.period, credit_ledger.period).
 */
final class CreditCalendar
{
    public static function timezone(): string
    {
        return config()->string('billing.timezone', 'Europe/Kyiv');
    }

    /** Перше число місяця моменту за Києвом, Y-m-d. */
    public static function period(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::timezone())->startOfMonth()->toDateString();
    }

    /** День моменту за Києвом, Y-m-d. */
    public static function day(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::timezone())->toDateString();
    }

    /** Останній день періоду, Y-m-d. */
    public static function periodEnd(string $period): string
    {
        return CarbonImmutable::parse($period, self::timezone())->endOfMonth()->toDateString();
    }

    /** Попередній період, Y-m-d. */
    public static function previousPeriod(string $period): string
    {
        return CarbonImmutable::parse($period, self::timezone())->subMonthNoOverflow()->startOfMonth()->toDateString();
    }

    /** Номер місяця періоду (1–12). */
    public static function month(string $period): int
    {
        return (int) CarbonImmutable::parse($period, self::timezone())->month;
    }

    /** Момент для запису в timestamptz. */
    public static function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone('UTC')->format('Y-m-d H:i:sP');
    }
}

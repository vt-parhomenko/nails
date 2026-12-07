<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Illuminate\Database\Connection;

/**
 * Суми у валюті провайдера → мікродолари за офіційним курсом НБУ на дату (fx_rates, арх. 8.9 [П]): курс дати або
 * останній відомий до неї (вихідні, свята, курс на завтра ще не опубліковано). Округлення вгору.
 */
final class FxRates
{
    public const string BASE = 'USD';

    /**
     * @throws UsageCostUnknown немає курсу чи сума неприпустима
     */
    public static function toMicros(Connection $db, string $amount, string $currency, string $day): int
    {
        if (! Decimal::isValid($amount)) {
            throw new UsageCostUnknown("Invalid amount [{$amount}].");
        }

        if ($currency === self::BASE) {
            return Decimal::scaled($amount, 6, roundUp: true);
        }

        $rate = self::rate($db, $currency, $day) ?? throw new UsageCostUnknown("No USD/{$currency} rate on or before {$day}.");
        $rateMicro = Decimal::scaled($rate, 6);

        if ($rateMicro <= 0) {
            throw new UsageCostUnknown("Invalid USD/{$currency} rate [{$rate}].");
        }

        // USD = amount / rate; мікродолари = amount × 10⁹ × 10³ / (rate × 10⁶), з округленням угору.
        $amountNano = Decimal::scaled($amount, 9, roundUp: true);

        return intdiv($amountNano * 1000 + $rateMicro - 1, $rateMicro);
    }

    /** Курс USD/$currency на дату або останній до неї, десятковий рядок. */
    public static function rate(Connection $db, string $currency, string $day): ?string
    {
        $rate = $db->table('fx_rates')
            ->where('pair', self::BASE.'/'.$currency)
            ->where('date', '<=', $day)
            ->orderByDesc('date')
            ->value('rate');

        return $rate === null ? null : (string) $rate;
    }
}

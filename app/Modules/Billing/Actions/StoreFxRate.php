<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Support\Decimal;
use App\Modules\Billing\Support\FxRates;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Офіційний курс НБУ на дату (fx:sync-nbu, арх. 8.9) → fx_rates: upsert за (pair, date). Глобальна таблиця, пише
 * планувальник під nails_app.
 *
 * @return bool чи змінився рядок (новий курс або уточнений)
 */
final class StoreFxRate
{
    public function handle(Connection $db, string $currency, string $date, string $rate): bool
    {
        if (! preg_match('/^[A-Z]{3}$/', $currency) || ! Decimal::isValid($rate) || Decimal::scaled($rate, 6) <= 0) {
            throw new InvalidArgumentException("Invalid rate [{$rate}] for [{$currency}].");
        }

        return $db->selectOne(<<<'SQL'
            insert into fx_rates as r (date, pair, rate, source, fetched_at) values (?, ?, ?::numeric, 'nbu', now())
            on conflict (pair, date) do update set rate = excluded.rate, fetched_at = excluded.fetched_at
             where r.rate is distinct from excluded.rate
            returning 1 as changed
            SQL, [$date, FxRates::BASE.'/'.$currency, $rate]) !== null;
    }
}

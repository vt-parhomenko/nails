<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Jobs\RolloverTenantCredits;
use App\Modules\Billing\Support\CreditCalendar;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\DatabaseManager;

/**
 * credits:rollover — щодня о 00:05 за Києвом (арх. 8.9, 9.5). 1 числа (а також після пропущеного запуску) кожен тенант,
 * чий баланс ще в минулому періоді, отримує expiry залишку й grant нового обсягу — задачею в його транзакції. Перелік
 * тенантів дає SECURITY DEFINER-функція tenants_for_period_rollover() (лише id, арх. 5.3): команда системна, без
 * контексту тенанта.
 */
final class RolloverCreditsCommand extends Command
{
    protected $signature = 'credits:rollover';

    protected $description = 'Expire last month credits and grant the monthly allowance at the start of a period';

    public function handle(DatabaseManager $db, Dispatcher $bus): int
    {
        $period = CreditCalendar::period(CarbonImmutable::now());
        $tenants = $db->connection(TenantDb::CONNECTION)->select('select tenant_id from tenants_for_period_rollover(?::date)', [$period]);

        foreach ($tenants as $row) {
            $bus->dispatch(new RolloverTenantCredits((string) $row->tenant_id));
        }

        $this->info(sprintf('Queued %d tenant(s) for the %s credit period.', count($tenants), $period));

        return self::SUCCESS;
    }
}

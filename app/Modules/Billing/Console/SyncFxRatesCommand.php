<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\StoreFxRate;
use App\Modules\Billing\Support\CreditCalendar;
use App\Modules\Billing\Support\FxRates;
use App\Modules\Billing\Support\NbuRates;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * fx:sync-nbu — щодня о 16:30 за Києвом (арх. 9.5): офіційний курс USD НБУ на сьогодні й на завтра (НБУ встановлює його
 * по обіді) → fx_rates. Курс завтра, якого ще немає, — не помилка; немає курсу ні сьогодні, ні в БД — помилка.
 */
final class SyncFxRatesCommand extends Command
{
    protected $signature = 'fx:sync-nbu {--date= : Дата Y-m-d замість «сьогодні й завтра»}';

    protected $description = 'Store the official NBU USD rate for today and tomorrow';

    public function handle(NbuRates $nbu, StoreFxRate $store, DatabaseManager $db): int
    {
        $connection = $db->connection(TenantDb::CONNECTION);
        $date = $this->option('date');

        if ($date !== null && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
            $this->error('--date must be Y-m-d.');

            return self::INVALID;
        }

        $today = is_string($date)
            ? CarbonImmutable::parse($date, CreditCalendar::timezone())->startOfDay()
            : CarbonImmutable::now(CreditCalendar::timezone())->startOfDay();

        $dates = $date === null ? [$today, $today->addDay()] : [$today];

        foreach ($dates as $index => $day) {
            try {
                $rate = $nbu->usd($day);
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());
                $rate = null;
            }

            if ($rate !== null) {
                $changed = $store->handle($connection, 'USD', $day->toDateString(), $rate);
                $this->info(sprintf('USD/UAH %s: %s%s', $day->toDateString(), $rate, $changed ? '' : ' (unchanged)'));

                continue;
            }

            $this->warn(sprintf('USD/UAH %s: no NBU rate yet.', $day->toDateString()));

            // Без курсу на першу дату й без збереженого — гривневі витрати не порахувати: задача має впасти (алерт).
            if ($index === 0 && FxRates::rate($connection, 'UAH', $day->toDateString()) === null) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}

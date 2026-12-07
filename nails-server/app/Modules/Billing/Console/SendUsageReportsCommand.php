<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Jobs\SendUsageReport;
use App\Modules\Billing\Support\CreditCalendar;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\DatabaseManager;

/**
 * reports:usage-staff — звіт про витрати майстрам (арх. 9.5): планувальник запускає щодня о 09:00 за Києвом, а звіт іде
 * щопонеділка (за поточний місяць) і 1 числа (підсумок минулого місяця; понеділок 1 числа — лише підсумок). Інші дні —
 * нічого. --kind=weekly|monthly — вручну, будь-якого дня. Тенанти — tenants_for_usage_report() (активні з балансом),
 * звіт кожного — задача в його транзакції.
 */
final class SendUsageReportsCommand extends Command
{
    protected $signature = 'reports:usage-staff {--kind= : weekly або monthly — надіслати сьогодні незалежно від дня тижня}';

    protected $description = 'Send masters the weekly and monthly credit usage report in percent';

    public function handle(DatabaseManager $db, Dispatcher $bus): int
    {
        $today = CarbonImmutable::now(CreditCalendar::timezone());
        $kind = $this->option('kind');

        if ($kind !== null && ! in_array($kind, [SendUsageReport::WEEKLY, SendUsageReport::MONTHLY], true)) {
            $this->error('--kind must be weekly or monthly.');

            return self::INVALID;
        }

        $kind ??= match (true) {
            $today->day === 1 => SendUsageReport::MONTHLY,
            $today->isMonday() => SendUsageReport::WEEKLY,
            default => null,
        };

        if ($kind === null) {
            $this->info('No usage report today.');

            return self::SUCCESS;
        }

        $tenants = $db->connection(TenantDb::CONNECTION)->select('select tenant_id from tenants_for_usage_report()');

        foreach ($tenants as $row) {
            $bus->dispatch(new SendUsageReport((string) $row->tenant_id, $kind, $today->toDateString()));
        }

        $this->info(sprintf('Queued the %s usage report for %d tenant(s).', $kind, count($tenants)));

        return self::SUCCESS;
    }
}

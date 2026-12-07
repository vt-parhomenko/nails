<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Billing\Actions\BuildCreditReport;
use App\Modules\Billing\Data\CreditReportRow;
use App\Modules\Billing\Data\UsdAmount;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\CreditOptions;
use App\Modules\Ops\Support\TenantArgument;
use App\Platform\Tenancy\OpsDb;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;

/**
 * credits:report (арх. 14.7): витрати за місяць — нараховано, витрачено й залишок кредитів, собівартість за видами
 * (LLM, STT, SMS, інше) і кількість платних викликів. З --tenant — під nails_app у транзакції тенанта, без нього —
 * міжтенантний звіт під nails_ops (OpsDb, арх. 5.5).
 *
 *   docker compose run --rm ops credits:report [--tenant=olena-nails] [--month=2026-12]
 */
final class CreditsReportCommand extends OperatorCommand
{
    protected $signature = 'credits:report
        {--tenant= : slug або id тенанта (без неї — усі тенанти)}
        {--month= : Місяць РРРР-ММ (без неї — поточний за Києвом)}';

    protected $description = 'Звіт витрат кредитів за місяць: тенант або всі тенанти';

    public function handle(TenantArgument $tenants, TenantDb $tenantDb, OpsDb $opsDb, BuildCreditReport $report): int
    {
        $month = $this->option('month');
        $month = is_string($month) ? $month : null;

        if ($month !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $this->components->error(__('ops.credits.invalid_month'));

            return self::FAILURE;
        }

        $tenant = $this->option('tenant');

        if (is_string($tenant)) {
            $tenantId = $tenants->resolve($tenant);

            if ($tenantId === null) {
                $this->components->error(__('ops.tenant_not_found', ['tenant' => $tenant]));

                return self::FAILURE;
            }

            /** @var list<CreditReportRow> $rows */
            $rows = $tenantDb->run($tenantId, fn (Connection $db): array => $report->handle($db, $month, $tenantId));
        } else {
            /** @var list<CreditReportRow> $rows */
            $rows = $opsDb->run(fn (Connection $db): array => $report->handle($db, $month));
        }

        if ($rows === []) {
            $this->components->info(__('ops.credits.report_empty', ['month' => $month ?? __('ops.credits.current_month')]));

            return self::SUCCESS;
        }

        $this->components->info(__('ops.credits.report_title', ['month' => substr($rows[0]->period, 0, 7)]));

        $this->table(
            ['slug', 'granted', 'spent', 'remaining', 'used', 'llm', 'stt', 'sms', 'other', 'calls'],
            array_map(fn (CreditReportRow $row): array => [
                $row->slug,
                CreditOptions::usd($row->granted),
                CreditOptions::usd($row->spent),
                CreditOptions::usd($row->remaining()),
                $row->usedPercent().'%',
                ...array_map(fn (UsageKind $kind): string => UsdAmount::format($row->costByKind[$kind->value] ?? 0), UsageKind::cases()),
                $row->events,
            ], $rows),
        );
        $this->line(__('ops.credits.report_legend'));

        return self::SUCCESS;
    }
}

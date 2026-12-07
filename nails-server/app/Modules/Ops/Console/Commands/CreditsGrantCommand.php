<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Billing\Actions\GrantCredits;
use App\Modules\Billing\Data\CreditGrant;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\CreditOptions;
use App\Modules\Ops\Support\OpsAuditLog;
use App\Modules\Ops\Support\TenantArgument;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * credits:grant (арх. 8.9, 14.7): разове поповнення поточного місяця з причиною — запис grant у незмінному журналі,
 * granted зростає одразу; згоряє 1 числа разом із залишком. Тенантна команда: під nails_app у TenantDb::run().
 *
 *   docker compose run --rm ops credits:grant olena-nails --usd=5 --reason="Пілот: додатковий обсяг"
 */
final class CreditsGrantCommand extends OperatorCommand
{
    protected $signature = 'credits:grant
        {tenant : slug або id тенанта}
        {--usd= : Скільки нарахувати, долари кредитів}
        {--reason= : Причина (у журнал кредитів)}';

    protected $description = 'Разово поповнити кредити тенанта на поточний місяць';

    public function handle(TenantArgument $tenants, TenantDb $tenantDb, GrantCredits $grant, OpsAuditLog $audit): int
    {
        $tenantId = $tenants->resolve((string) $this->argument('tenant'));

        if ($tenantId === null) {
            $this->components->error(__('ops.tenant_not_found', ['tenant' => $this->argument('tenant')]));

            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));

        try {
            $credits = CreditOptions::usdOption($this->option('usd'), '--usd');

            if ($credits <= 0) {
                throw new InvalidArgumentException((string) __('ops.credits.invalid_usd', ['option' => '--usd']));
            }

            if ($reason === '' || mb_strlen($reason) > 500) {
                throw new InvalidArgumentException((string) __('ops.credits.invalid_reason'));
            }

            /** @var CreditGrant $result */
            $result = $tenantDb->run($tenantId, fn (Connection $db): CreditGrant => $grant->handle($db, $tenantId, $credits, $reason, $audit->operator(), CarbonImmutable::now()));
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(__('ops.credits.granted', [
            'usd' => CreditOptions::usd($result->credits),
            'period' => substr($result->period, 0, 7),
        ]));
        $this->components->twoColumnDetail(__('ops.credits.balance'), sprintf(
            '%s / %s (%d%%)',
            CreditOptions::usd($result->granted - $result->spent),
            CreditOptions::usd($result->granted),
            $result->remainingPercent(),
        ));

        return self::SUCCESS;
    }
}

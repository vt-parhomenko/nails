<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Billing\Actions\SetCreditAllowance;
use App\Modules\Billing\Contracts\CreditAllowances;
use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Data\CreditAllowance;
use App\Modules\Billing\Enums\RunBudget;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\CreditOptions;
use App\Modules\Ops\Support\OpsAuditLog;
use App\Modules\Ops\Support\TenantArgument;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * credits:set-allowance (арх. 8.9, 14.7): ліміт кредитів тенанта — новий рядок історії credit_allowances. Не передані
 * опції лишаються як були (або типові з config billing.defaults). Денний ліміт, бюджет ходу, частка клієнтського агента,
 * націнка й SMS діють одразу; місячний обсяг — з наступного місяця (перший ліміт тенанта — одразу); разове поповнення —
 * credits:grant. Тенантна команда: під nails_app у TenantDb::run() (арх. 5.5).
 *
 *   docker compose run --rm ops credits:set-allowance olena-nails --monthly-usd=10 --daily-ai-usd=3 --per-turn-usd=0.05
 */
final class CreditsSetAllowanceCommand extends OperatorCommand
{
    protected $signature = 'credits:set-allowance
        {tenant : slug або id тенанта}
        {--monthly-usd= : Місячний обсяг кредитів, долари (10)}
        {--daily-ai-usd= : Денний ліміт AI, долари (3)}
        {--per-turn-usd= : Бюджет однієї команди агента майстра, долари собівартості (0.05)}
        {--client-share= : Частка клієнтського агента в денному ліміті AI, від 0 до 1 (0.6)}
        {--markup= : Націнка, від 1 до 10 (1.0)}
        {--sms= : on або off — чи можна витрачати кредити на SMS}
        {--note= : Примітка до зміни}';

    protected $description = 'Задати ліміт кредитів тенанта: місячний обсяг, денний ліміт AI, бюджет ходу, SMS';

    public function handle(TenantArgument $tenants, TenantDb $tenantDb, SetCreditAllowance $set, CreditAllowances $allowances, OpsAuditLog $audit): int
    {
        $tenantId = $tenants->resolve((string) $this->argument('tenant'));

        if ($tenantId === null) {
            $this->components->error(__('ops.tenant_not_found', ['tenant' => $this->argument('tenant')]));

            return self::FAILURE;
        }

        $changes = array_filter([
            'monthly' => $this->option('monthly-usd'),
            'daily' => $this->option('daily-ai-usd'),
            'turn' => $this->option('per-turn-usd'),
            'share' => $this->option('client-share'),
            'markup' => $this->option('markup'),
            'sms' => $this->option('sms'),
        ], fn (mixed $value): bool => $value !== null);
        $note = $this->option('note');

        try {
            /** @var array{CreditAllowance, bool} $result */
            $result = $tenantDb->run($tenantId, function (Connection $db) use ($tenantId, $changes, $set, $allowances, $audit, $note): array {
                $current = $allowances->current($tenantId)?->settings;

                if ($current !== null && $changes === []) {
                    throw new InvalidArgumentException((string) __('ops.credits.nothing_to_change'));
                }

                $settings = CreditOptions::apply($current ?? AllowanceSettings::defaults(), $changes);

                return [$set->handle($db, $tenantId, $settings, $audit->operator(), is_string($note) ? $note : null, CarbonImmutable::now()), $current === null];
            });
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        [$allowance, $first] = $result;
        $settings = $allowance->settings;

        $this->components->info(__($first ? 'ops.credits.allowance_first' : 'ops.credits.allowance_set'));
        $this->components->twoColumnDetail(__('ops.credits.monthly'), CreditOptions::usd($settings->monthlyCredits));
        $this->components->twoColumnDetail(__('ops.credits.daily_ai'), CreditOptions::usd($settings->dailyAiCap));
        $this->components->twoColumnDetail(__('ops.credits.per_turn'), CreditOptions::usd($settings->runBudget(RunBudget::MasterTurn)));
        $this->components->twoColumnDetail(__('ops.credits.client_share'), $settings->clientAgentShare);
        $this->components->twoColumnDetail(__('ops.credits.markup'), $settings->markup);
        $this->components->twoColumnDetail('SMS', $settings->smsEnabled ? 'on' : 'off');

        return self::SUCCESS;
    }
}

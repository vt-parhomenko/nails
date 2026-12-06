<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Data\CreditAllowance;
use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Support\AllowanceRows;
use App\Modules\Billing\Support\CreditBalances;
use App\Modules\Billing\Support\CreditCalendar;
use App\Modules\Billing\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Новий ліміт тенанта (credits:set-allowance, tenant:create; арх. 4.9, 8.9, 14.7): рядок історії credit_allowances, що
 * діє з $now. Денний ліміт AI, частка клієнтського агента, націнка, бюджети ходу й SMS діють одразу; місячний обсяг —
 * з наступного періоду, крім першого ліміту тенанта: тоді обсяг поточного місяця нараховується одразу (grant:{period}).
 * Разове поповнення поточного місяця — credits:grant.
 *
 * Приймає з'єднання викликача: tenant:create пише під nails_ops у своїй транзакції, консоль — під nails_app у
 * TenantDb::run().
 */
final readonly class SetCreditAllowance
{
    public function __construct(private CreditBalances $balances) {}

    public function handle(
        Connection $db,
        string $tenantId,
        AllowanceSettings $settings,
        string $setBy,
        ?string $note,
        CarbonImmutable $now,
    ): CreditAllowance {
        $first = ! AllowanceRows::exists($db, $tenantId);
        $id = (string) Str::uuid7();

        $db->table('credit_allowances')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'effective_from' => CreditCalendar::moment($now),
            'monthly_credits' => $settings->monthlyCredits,
            'markup' => $settings->markup,
            'daily_ai_cap' => $settings->dailyAiCap,
            'client_agent_share' => $settings->clientAgentShare,
            'run_budgets' => json_encode($settings->runBudgets, JSON_THROW_ON_ERROR),
            'sms_enabled' => $settings->smsEnabled,
            'note' => $note === null ? null : mb_substr($note, 0, 500),
            'set_by' => mb_substr($setBy, 0, 100),
            'created_at' => CreditCalendar::moment($now),
        ]);

        $balance = $this->balances->lock($db, $tenantId, $now);

        if ($first && $settings->monthlyCredits > 0 && Ledger::add($db, $tenantId, $balance->period, LedgerEntryType::Grant, $settings->monthlyCredits, "grant:{$balance->period}", $setBy, note: 'first allowance')) {
            $this->balances->grant($db, $tenantId, $balance, $settings->monthlyCredits);
        }

        return new CreditAllowance($id, $now, $settings, $setBy, $note);
    }
}

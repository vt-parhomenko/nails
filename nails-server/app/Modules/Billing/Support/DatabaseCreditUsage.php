<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Contracts\CreditUsage;
use App\Modules\Billing\Data\UsageShares;
use App\Modules\Billing\Data\UsageSummary;
use App\Modules\Billing\Enums\CreditState;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use stdClass;

/**
 * Відсотки кредитів тенанта (арх. 8.9, 9.5) з credit_balances, credit_daily_usage і credit_ledger у транзакції тенанта
 * викликача. Нічого не змінює: якщо баланс ще в минулому місяці (перехід о 00:05 ще не відбувся), показує новий
 * період так, ніби перехід уже був, — обсяг чинного ліміту й нуль витрат.
 */
final readonly class DatabaseCreditUsage implements CreditUsage
{
    public function __construct(private DatabaseManager $db) {}

    public function summary(string $tenantId, CarbonImmutable $now): UsageSummary
    {
        $db = $this->connection();
        $period = CreditCalendar::period($now);
        $allowance = AllowanceRows::current($db, $tenantId, $now)?->settings;
        $row = $db->table('credit_balances')->where('tenant_id', $tenantId)->first(['period', 'granted', 'spent', 'staff_alert_percent']);
        $current = $row instanceof stdClass && (string) $row->period >= $period;
        // Майстру вже сказали «вичерпано» (відмова в критичній зоні, CreditBalances::refuse()) — показуємо те саме, доки
        // залишок не зросте чи не почнеться новий період; так само з денним лімітом AI (CreditBalances::markDailyLimit()).
        $exhausted = $current && $row->staff_alert_percent !== null && (int) $row->staff_alert_percent === 0;

        [$granted, $spent] = match (true) {
            ! $row instanceof stdClass => [0, 0],
            ! $current => [$allowance === null ? 0 : $allowance->monthlyCredits, 0],
            default => [(int) $row->granted, (int) $row->spent],
        };

        $today = $db->table('credit_daily_usage')
            ->where('tenant_id', $tenantId)
            ->where('day', CreditCalendar::day($now))
            ->first(['ai_spent', 'ai_limit_alerted']);

        $aiLimitAlerted = $today instanceof stdClass && (bool) $today->ai_limit_alerted;
        $aiToday = $today instanceof stdClass ? (int) $today->ai_spent : 0;

        return new UsageSummary(
            remainingPercent: $exhausted ? 0 : CreditMath::remainingPercent($granted, $spent),
            state: $exhausted ? CreditState::Exhausted : CreditMath::state($granted, $spent),
            periodEndsOn: CreditCalendar::periodEnd($period),
            aiDailyLimitReached: $allowance === null || $aiLimitAlerted || $aiToday >= $allowance->dailyAiCap,
        );
    }

    public function shares(string $tenantId, string $period): ?UsageShares
    {
        $sums = $this->connection()->selectOne(<<<'SQL'
            select coalesce(sum(credits) filter (where entry_type = 'grant'), 0) as granted,
                   coalesce(sum(-credits) filter (where entry_type in ('usage', 'adjustment', 'refund') and usage_kind in ('llm', 'stt')), 0) as ai,
                   coalesce(sum(-credits) filter (where entry_type in ('usage', 'adjustment', 'refund') and usage_kind = 'sms'), 0) as sms,
                   coalesce(sum(-credits) filter (where entry_type in ('usage', 'adjustment', 'refund') and (usage_kind = 'other' or usage_kind is null)), 0) as other
              from credit_ledger
             where tenant_id = ? and period = ?
            SQL, [$tenantId, $period]);

        $granted = (int) ($sums->granted ?? 0);

        if ($granted <= 0) {
            return null;
        }

        $ai = (int) $sums->ai;
        $sms = (int) $sums->sms;
        $other = (int) $sums->other;

        return new UsageShares(
            period: $period,
            remainingPercent: CreditMath::remainingPercent($granted, $ai + $sms + $other),
            usedPercent: CreditMath::sharePercent($ai + $sms + $other, $granted),
            aiPercent: CreditMath::sharePercent($ai, $granted),
            smsPercent: CreditMath::sharePercent($sms, $granted),
            otherPercent: CreditMath::sharePercent($other, $granted),
        );
    }

    private function connection(): Connection
    {
        return $this->db->connection(TenantDb::CONNECTION);
    }
}

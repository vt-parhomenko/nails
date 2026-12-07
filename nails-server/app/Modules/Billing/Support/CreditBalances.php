<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Events\CreditsExhausted;
use App\Modules\Billing\Events\CreditsLow;
use App\Modules\Billing\Events\CreditUsageThresholdReached;
use App\Modules\Billing\Events\DailyAiLimitReached;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;
use stdClass;

/**
 * Баланс кредитів тенанта (credit_balances, credit_daily_usage, арх. 4.9, 8.9) — спільна частина перевірки, запису факту,
 * поповнення й переходу періоду. Працює в транзакції тенанта викликача й лише під блокуванням рядка балансу
 * (lock()): так усі зміни балансу й денних витрат одного тенанта серіалізовані.
 *
 * - Перехід періоду ліниво робить сам lock(): якщо рядок ще в минулому місяці (за Києвом), залишок згорає (expiry), а
 *   новий обсяг чинного ліміту нараховується (grant) — ті самі записи, що й у credits:rollover опівночі 1 числа.
 * - Тенант без ліміту отримує порожній баланс (granted = 0): платні виклики не проходять, а факти все одно обліковано.
 * - Пороги сповіщень: майстру — за залишком (20/5/0 %), власнику системи — за використанням (80/95/100 %), кожен поріг
 *   один раз за період; повернення залишку вище порогу (поповнення, повернення кредитів) знову «озброює» його.
 *   Відмова перевірки в критичній зоні — «вичерпано» (refuse()). Денний ліміт AI — одне сповіщення за добу. Події —
 *   після коміту.
 */
final readonly class CreditBalances
{
    public function __construct(private Dispatcher $events) {}

    /** Баланс поточного періоду моменту $now під FOR UPDATE. */
    public function lock(Connection $db, string $tenantId, CarbonImmutable $now): BalanceRow
    {
        $period = CreditCalendar::period($now);
        $row = $this->select($db, $tenantId);

        if ($row === null) {
            // Паралельна вставка того самого тенанта — ON CONFLICT DO NOTHING, далі обидві чекають на один рядок.
            $db->table('credit_balances')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'period' => $period,
                'granted' => 0,
                'spent' => 0,
                'updated_at' => $db->raw('now()'),
            ]);
            $row = $this->select($db, $tenantId) ?? throw new LogicException("Credit balance of tenant [{$tenantId}] is not visible.");
        }

        return $row->period < $period ? $this->rollOver($db, $tenantId, $row, $period, $now) : $row;
    }

    /**
     * Списання (додатне $credits) чи повернення (від'ємне) з поточного балансу і денних витрат доби $day, сповіщення.
     */
    public function spend(
        Connection $db,
        string $tenantId,
        BalanceRow $row,
        int $credits,
        UsageKind $kind,
        UsagePurpose $purpose,
        string $day,
        ?AllowanceSettings $allowance,
    ): BalanceRow {
        $after = $this->store($db, $tenantId, $row, $row->granted, $row->spent + $credits);

        $daily = $db->selectOne(<<<'SQL'
            insert into credit_daily_usage as d (tenant_id, day, ai_spent, client_agent_spent, sms_spent, other_spent)
            values (?, ?, ?, ?, ?, ?)
            on conflict (tenant_id, day) do update set
              ai_spent = d.ai_spent + excluded.ai_spent,
              client_agent_spent = d.client_agent_spent + excluded.client_agent_spent,
              sms_spent = d.sms_spent + excluded.sms_spent,
              other_spent = d.other_spent + excluded.other_spent
            returning ai_spent, ai_limit_alerted
            SQL, [
            $tenantId,
            $day,
            $kind->isAi() ? $credits : 0,
            $kind->isAi() && $purpose === UsagePurpose::ClientAgent ? $credits : 0,
            $kind === UsageKind::Sms ? $credits : 0,
            $kind === UsageKind::Other ? $credits : 0,
        ]);

        $cap = $allowance === null ? 0 : $allowance->dailyAiCap;
        // Корекція факту минулої доби не сповіщає про ліміт, що вже скинувся.
        $today = $day === CreditCalendar::day(CarbonImmutable::now());

        if ($today && $kind->isAi() && $credits > 0 && $daily instanceof stdClass && ! $daily->ai_limit_alerted && (int) $daily->ai_spent >= $cap) {
            $this->markDailyLimit($db, $tenantId, $day);
        }

        return $after;
    }

    /** Поповнення на $credits (вже записане в журнал викликачем). */
    public function grant(Connection $db, string $tenantId, BalanceRow $row, int $credits): BalanceRow
    {
        return $this->store($db, $tenantId, $row, $row->granted + $credits, $row->spent);
    }

    /**
     * Виклик відхилено, бо кредитів не вистачає на оцінку (арх. 8.11). Якщо залишок уже в критичній зоні (≤ 5 %) чи ліміту
     * немає, для майстра це «кредити вичерпано» (0 %), для власника системи — 100 %: крихти, меншої за виклик, не
     * вистачає ні на що. Позначка staff_alert_percent = 0 тримається, доки залишок не зросте (поповнення, повернення) чи
     * не почнеться новий період, і GET /usage показує те саме (DatabaseCreditUsage). Вище критичної зони відмова означає
     * завелику оцінку, а не вичерпання: пороги лишаються фактичними, сповіщень немає.
     */
    public function refuse(Connection $db, string $tenantId, BalanceRow $row, bool $withoutAllowance): void
    {
        if ($withoutAllowance || CreditMath::critical($row->granted, $row->spent)) {
            $this->alert($db, $tenantId, $row, staffLevel: 0, ownerLevel: $this->ownerThresholds() === [] ? null : max($this->ownerThresholds()), rearm: false);
        }
    }

    /** Денний ліміт AI доби вичерпано: одне сповіщення за добу (позначка в credit_daily_usage). */
    public function markDailyLimit(Connection $db, string $tenantId, string $day): void
    {
        $marked = $db->selectOne(<<<'SQL'
            insert into credit_daily_usage as d (tenant_id, day, ai_limit_alerted) values (?, ?, true)
            on conflict (tenant_id, day) do update set ai_limit_alerted = true where d.ai_limit_alerted = false
            returning ai_limit_alerted
            SQL, [$tenantId, $day]);

        if ($marked !== null) {
            $this->events->dispatch(new DailyAiLimitReached($tenantId, $day));
        }
    }

    /**
     * Денні витрати доби (кредити) або нулі.
     *
     * @return array{ai: int, client_agent: int, sms: int, other: int, alerted: bool}
     */
    public function daily(Connection $db, string $tenantId, string $day): array
    {
        $row = $db->table('credit_daily_usage')->where('tenant_id', $tenantId)->where('day', $day)->first();

        return [
            'ai' => (int) ($row->ai_spent ?? 0),
            'client_agent' => (int) ($row->client_agent_spent ?? 0),
            'sms' => (int) ($row->sms_spent ?? 0),
            'other' => (int) ($row->other_spent ?? 0),
            'alerted' => (bool) ($row->ai_limit_alerted ?? false),
        ];
    }

    private function select(Connection $db, string $tenantId): ?BalanceRow
    {
        $row = $db->table('credit_balances')->where('tenant_id', $tenantId)->lockForUpdate()->first();

        return $row instanceof stdClass ? new BalanceRow(
            period: (string) $row->period,
            granted: (int) $row->granted,
            spent: (int) $row->spent,
            staffAlertPercent: $row->staff_alert_percent === null ? null : (int) $row->staff_alert_percent,
            ownerAlertPercent: $row->owner_alert_percent === null ? null : (int) $row->owner_alert_percent,
        ) : null;
    }

    /**
     * Перехід у період $period (арх. 8.9): залишок минулого згорає (expiry; перевитрата не переноситься), обсяг чинного
     * ліміту нараховується (grant), пороги сповіщень скидаються. Пропущені місяці не нараховуються.
     */
    private function rollOver(Connection $db, string $tenantId, BalanceRow $row, string $period, CarbonImmutable $now): BalanceRow
    {
        if ($row->remaining() > 0) {
            Ledger::addOnce($db, $tenantId, $row->period, LedgerEntryType::Expiry, -$row->remaining(), "expiry:{$row->period}", note: 'period end');
        }

        $monthly = AllowanceRows::current($db, $tenantId, $now)?->settings->monthlyCredits ?? 0;

        if ($monthly > 0) {
            Ledger::addOnce($db, $tenantId, $period, LedgerEntryType::Grant, $monthly, "grant:{$period}", note: 'monthly allowance');
        }

        $db->table('credit_balances')->where('tenant_id', $tenantId)->update([
            'period' => $period,
            'granted' => $monthly,
            'spent' => 0,
            'staff_alert_percent' => null,
            'owner_alert_percent' => null,
            'updated_at' => $db->raw('now()'),
        ]);

        return new BalanceRow($period, $monthly, 0, null, null);
    }

    private function store(Connection $db, string $tenantId, BalanceRow $row, int $granted, int $spent): BalanceRow
    {
        $db->table('credit_balances')->where('tenant_id', $tenantId)->update([
            'granted' => $granted,
            'spent' => $spent,
            'updated_at' => $db->raw('now()'),
        ]);

        $after = new BalanceRow($row->period, $granted, $spent, $row->staffAlertPercent, $row->ownerAlertPercent);

        return $this->alert(
            $db,
            $tenantId,
            $after,
            CreditMath::remainingLevel($granted, $spent, $this->staffThresholds()),
            CreditMath::usedLevel($granted, $spent, $this->ownerThresholds()),
            rearm: $after->remaining() > $row->remaining(),
        );
    }

    /**
     * Новий пройдений поріг глибший за надісланий — сповіщення й позначка. Якщо залишок зріс ($rearm: поповнення,
     * повернення) і рівень повернувся вище — позначка знижується (поріг знову «озброєно»), без сповіщення. Списання
     * позначку не знижує: «вичерпано» після відмови (refuse()) не змінюється на фактичні 5 % наступним дрібним викликом.
     */
    private function alert(Connection $db, string $tenantId, BalanceRow $row, ?int $staffLevel, ?int $ownerLevel, bool $rearm): BalanceRow
    {
        $staffFires = $staffLevel !== null && ($row->staffAlertPercent === null || $staffLevel < $row->staffAlertPercent);
        $ownerFires = $ownerLevel !== null && ($row->ownerAlertPercent === null || $ownerLevel > $row->ownerAlertPercent);
        $staffStored = $staffFires || ($rearm && ($staffLevel === null || $staffLevel > ($row->staffAlertPercent ?? 100))) ? $staffLevel : $row->staffAlertPercent;
        $ownerStored = $ownerFires || ($rearm && ($ownerLevel === null || $ownerLevel < ($row->ownerAlertPercent ?? 0))) ? $ownerLevel : $row->ownerAlertPercent;

        if ($staffStored !== $row->staffAlertPercent || $ownerStored !== $row->ownerAlertPercent) {
            $db->table('credit_balances')->where('tenant_id', $tenantId)->update([
                'staff_alert_percent' => $staffStored,
                'owner_alert_percent' => $ownerStored,
            ]);
        }

        if ($staffFires) {
            $this->events->dispatch($staffLevel === 0
                ? new CreditsExhausted($tenantId, $row->period)
                : new CreditsLow($tenantId, $row->period, $staffLevel));
        }

        if ($ownerFires) {
            $this->events->dispatch(new CreditUsageThresholdReached($tenantId, $row->period, $ownerLevel));
        }

        return new BalanceRow($row->period, $row->granted, $row->spent, $staffStored, $ownerStored);
    }

    /** @return list<int> */
    private function staffThresholds(): array
    {
        /** @var list<int> */
        return array_values(array_map('intval', (array) config('billing.alerts.staff_remaining_percent', [])));
    }

    /** @return list<int> */
    private function ownerThresholds(): array
    {
        /** @var list<int> */
        return array_values(array_map('intval', (array) config('billing.alerts.owner_used_percent', [])));
    }
}

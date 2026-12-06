<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Data\CreditAllowance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Читання лімітів тенанта (credit_allowances — історія, кожна зміна — новий рядок). Чинний — останній з effective_from
 * не пізніше моменту.
 */
final class AllowanceRows
{
    public static function current(Connection $db, string $tenantId, CarbonImmutable $at): ?CreditAllowance
    {
        $row = $db->table('credit_allowances')
            ->where('tenant_id', $tenantId)
            ->where('effective_from', '<=', CreditCalendar::moment($at))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        return $row instanceof stdClass ? self::fromRow($row) : null;
    }

    public static function exists(Connection $db, string $tenantId): bool
    {
        return $db->table('credit_allowances')->where('tenant_id', $tenantId)->exists();
    }

    public static function fromRow(stdClass $row): CreditAllowance
    {
        /** @var array<string, mixed> $budgets */
        $budgets = json_decode((string) $row->run_budgets, true, flags: JSON_THROW_ON_ERROR);
        $defaults = AllowanceSettings::defaults()->runBudgets;

        return new CreditAllowance(
            id: (string) $row->id,
            effectiveFrom: CarbonImmutable::parse((string) $row->effective_from),
            settings: new AllowanceSettings(
                monthlyCredits: (int) $row->monthly_credits,
                dailyAiCap: (int) $row->daily_ai_cap,
                clientAgentShare: self::trimDecimal((string) $row->client_agent_share),
                markup: self::trimDecimal((string) $row->markup),
                // Бюджет, якого не було на час запису (новий вид ходу), — типовий.
                runBudgets: array_map(fn (mixed $value): int => is_int($value) ? $value : 0, $budgets + $defaults),
                smsEnabled: (bool) $row->sms_enabled,
            ),
            setBy: (string) $row->set_by,
            note: $row->note === null ? null : (string) $row->note,
        );
    }

    /** numeric(6,3) '1.000' → '1', '0.600' → '0.6'. */
    private static function trimDecimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}

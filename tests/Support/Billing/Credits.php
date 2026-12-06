<?php

namespace Tests\Support\Billing;

use App\Modules\Billing\Actions\SetCreditAllowance;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Data\RecordedUsage;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Support\CreditMath;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Фікстури обліку витрат (задача 1.5.1): ліміт тими самими Actions, що й консоль, штучні факти платних викликів через
 * CostMeter і читання стану через pgsql_migrator (BYPASSRLS — щоб бачити, що справді записано).
 */
final class Credits
{
    /**
     * Ліміт тенанта в доларах (кредит = мікродолар × націнка).
     *
     * @param  array<string, string>  $budgets  RunBudget value => долари
     */
    public static function allowance(
        string $tenantId,
        string $monthlyUsd = '10',
        string $dailyAiUsd = '3',
        string $share = '0.6',
        string $markup = '1',
        bool $sms = true,
        array $budgets = [],
    ): void {
        $defaults = AllowanceSettings::defaults();
        $settings = new AllowanceSettings(
            monthlyCredits: CreditMath::usdToMicros($monthlyUsd),
            dailyAiCap: CreditMath::usdToMicros($dailyAiUsd),
            clientAgentShare: $share,
            markup: $markup,
            runBudgets: array_map(CreditMath::usdToMicros(...), $budgets) + $defaults->runBudgets,
            smsEnabled: $sms,
        );

        app(TenantDb::class)->run($tenantId, fn (Connection $db) => app(SetCreditAllowance::class)
            ->handle($db, $tenantId, $settings, 'test', null, CarbonImmutable::now()));
    }

    /** Штучний факт платного виклику (кредити = мікродолари при націнці 1). */
    public static function use(
        string $tenantId,
        int $micros,
        UsageKind $kind = UsageKind::Llm,
        UsagePurpose $purpose = UsagePurpose::MasterAgent,
        ?string $externalId = null,
        CostStatus $status = CostStatus::Final,
        string $provider = 'openrouter',
    ): RecordedUsage {
        return app(CostMeter::class)->record(new UsageRecord(
            tenantId: $tenantId,
            kind: $kind,
            purpose: $purpose,
            provider: $provider,
            externalId: $externalId ?? 'gen-'.Str::random(24),
            costMicros: $micros,
            costStatus: $status,
            model: $kind === UsageKind::Llm ? 'anthropic/claude-haiku-5.5' : null,
        ));
    }

    /** @return array{period: string, granted: int, spent: int, staff_alert: ?int, owner_alert: ?int}|null */
    public static function balance(string $tenantId): ?array
    {
        $row = DB::connection('pgsql_migrator')->table('credit_balances')->where('tenant_id', $tenantId)->first();

        return $row === null ? null : [
            'period' => (string) $row->period,
            'granted' => (int) $row->granted,
            'spent' => (int) $row->spent,
            'staff_alert' => $row->staff_alert_percent === null ? null : (int) $row->staff_alert_percent,
            'owner_alert' => $row->owner_alert_percent === null ? null : (int) $row->owner_alert_percent,
        ];
    }

    /**
     * Записи журналу тенанта в порядку додавання: [entry_type, credits, period].
     *
     * @return list<array{string, int, string}>
     */
    public static function ledger(string $tenantId): array
    {
        return DB::connection('pgsql_migrator')->table('credit_ledger')->where('tenant_id', $tenantId)->orderBy('id')
            ->get(['entry_type', 'credits', 'period'])
            ->map(fn (object $row): array => [(string) $row->entry_type, (int) $row->credits, (string) $row->period])
            ->values()->all();
    }

    /** @return array{ai: int, client_agent: int, sms: int, other: int, alerted: bool} */
    public static function daily(string $tenantId, string $day): array
    {
        $row = DB::connection('pgsql_migrator')->table('credit_daily_usage')->where('tenant_id', $tenantId)->where('day', $day)->first();

        return [
            'ai' => (int) ($row->ai_spent ?? 0),
            'client_agent' => (int) ($row->client_agent_spent ?? 0),
            'sms' => (int) ($row->sms_spent ?? 0),
            'other' => (int) ($row->other_spent ?? 0),
            'alerted' => (bool) ($row->ai_limit_alerted ?? false),
        ];
    }

    /** Курс НБУ USD/UAH на дату. */
    public static function rate(string $date, string $rate): void
    {
        DB::connection('pgsql_migrator')->table('fx_rates')->insert(['date' => $date, 'pair' => 'USD/UAH', 'rate' => $rate, 'source' => 'nbu']);
    }
}

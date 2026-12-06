<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\RecordedUsage;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use App\Modules\Billing\Support\AllowanceRows;
use App\Modules\Billing\Support\CreditBalances;
use App\Modules\Billing\Support\CreditCalendar;
use App\Modules\Billing\Support\CreditMath;
use App\Modules\Billing\Support\FxRates;
use App\Modules\Billing\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Факт платного виклику (арх. 8.9, кроки 3–4): в одній транзакції тенанта — рядок usage_events (UNIQUE (tenant_id,
 * provider, external_id): повтор нічого не списує), запис usage у credit_ledger (кредити = собівартість × націнка
 * чинного ліміту, угору), spent і денні витрати, пороги сповіщень. Блокування — рядок події, потім баланс (той самий
 * порядок, що в FinalizeUsageCost і RefundUsage).
 */
final readonly class RecordUsage
{
    public function __construct(private CreditBalances $balances) {}

    /**
     * @throws UsageCostUnknown
     */
    public function handle(Connection $db, UsageRecord $usage, CarbonImmutable $now): RecordedUsage
    {
        $day = CreditCalendar::day($now);
        $micros = $usage->costMicros ?? FxRates::toMicros($db, (string) $usage->costNative, (string) $usage->currency, $day);
        $id = (string) Str::uuid7();

        $inserted = $db->table('usage_events')->insertOrIgnore([
            'id' => $id,
            'tenant_id' => $usage->tenantId,
            'kind' => $usage->kind->value,
            'purpose' => $usage->purpose->value,
            'turn_id' => $usage->turnId,
            'outbound_message_id' => $usage->outboundMessageId,
            'provider' => $usage->provider,
            'model' => $usage->model,
            'external_id' => $usage->externalId,
            'prompt_tokens' => $usage->promptTokens,
            'completion_tokens' => $usage->completionTokens,
            'cached_tokens' => $usage->cachedTokens,
            'reasoning_tokens' => $usage->reasoningTokens,
            'audio_seconds' => $usage->audioSeconds,
            'sms_segments' => $usage->smsSegments,
            'cost_native' => $usage->costNative,
            'currency' => $usage->currency,
            'cost_micros' => $micros,
            'cost_status' => $usage->costStatus->value,
            'latency_ms' => $usage->latencyMs,
            'status' => $usage->status->value,
            'created_at' => CreditCalendar::moment($now),
            'updated_at' => CreditCalendar::moment($now),
        ]);

        if ($inserted === 0) {
            $existing = $db->table('usage_events')
                ->where('tenant_id', $usage->tenantId)
                ->where('provider', $usage->provider)
                ->where('external_id', $usage->externalId)
                ->value('id');

            return new RecordedUsage((string) $existing, 0, true);
        }

        $balance = $this->balances->lock($db, $usage->tenantId, $now);
        $allowance = AllowanceRows::current($db, $usage->tenantId, $now)?->settings;
        $credits = CreditMath::credits($micros, $allowance?->markupMilli() ?? 1000);

        Ledger::addOnce(
            $db,
            $usage->tenantId,
            $balance->period,
            LedgerEntryType::Usage,
            -$credits,
            Ledger::usageKey($usage->provider, $usage->externalId),
            kind: $usage->kind,
            usageEventId: $id,
        );
        $this->balances->spend($db, $usage->tenantId, $balance, $credits, $usage->kind, $usage->purpose, $day, $allowance);

        return new RecordedUsage($id, $credits, false);
    }
}

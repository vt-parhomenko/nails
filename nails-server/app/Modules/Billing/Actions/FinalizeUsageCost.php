<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Enums\UsageStatus;
use App\Modules\Billing\Support\AllowanceRows;
use App\Modules\Billing\Support\CreditBalances;
use App\Modules\Billing\Support\CreditCalendar;
use App\Modules\Billing\Support\CreditMath;
use App\Modules\Billing\Support\Ledger;
use App\Modules\Billing\Support\UsageEvents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use stdClass;

/**
 * Оцінка → фактична вартість (арх. 8.9, крок 5: id генерації без usage.cost, фактична ціна SMS після фінального
 * статусу): один раз на факт. Різниця списання — запис adjustment у журналі, spent і денні витрати доби самого виклику.
 */
final readonly class FinalizeUsageCost
{
    public function __construct(private CreditBalances $balances) {}

    /**
     * @return int|null зміна списання в кредитах; null — факту немає, він уже фактичний або повернутий
     */
    public function handle(Connection $db, string $tenantId, string $provider, string $externalId, int $costMicros, CarbonImmutable $now): ?int
    {
        if ($costMicros < 0) {
            throw new InvalidArgumentException('A cost cannot be negative.');
        }

        $event = UsageEvents::lock($db, $tenantId, $provider, $externalId);

        if (! $event instanceof stdClass || $event->cost_status !== CostStatus::Estimated->value || $event->status === UsageStatus::Refunded->value) {
            return null;
        }

        $kind = UsageKind::from((string) $event->kind);
        $charged = -UsageEvents::creditsSum($db, $tenantId, (string) $event->id);
        $balance = $this->balances->lock($db, $tenantId, $now);
        $allowance = AllowanceRows::current($db, $tenantId, $now)?->settings;
        $delta = CreditMath::credits($costMicros, $allowance?->markupMilli() ?? 1000) - $charged;

        $db->table('usage_events')->where('tenant_id', $tenantId)->where('id', $event->id)->update([
            'cost_micros' => $costMicros,
            'cost_status' => CostStatus::Final->value,
            'updated_at' => CreditCalendar::moment($now),
        ]);

        if ($delta !== 0) {
            Ledger::addOnce($db, $tenantId, $balance->period, LedgerEntryType::Adjustment, -$delta, "adjust:{$provider}:{$externalId}", kind: $kind, usageEventId: (string) $event->id);
            $this->balances->spend($db, $tenantId, $balance, $delta, $kind, UsagePurpose::from((string) $event->purpose), UsageEvents::day($event), $allowance);
        }

        return $delta;
    }
}

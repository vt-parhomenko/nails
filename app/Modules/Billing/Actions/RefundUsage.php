<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Enums\UsageStatus;
use App\Modules\Billing\Support\AllowanceRows;
use App\Modules\Billing\Support\CreditBalances;
use App\Modules\Billing\Support\CreditCalendar;
use App\Modules\Billing\Support\Ledger;
use App\Modules\Billing\Support\UsageEvents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Повернення кредитів за факт (арх. 8.9: SMS із фінальним статусом Rejected, Failed, Cancelled — етап 2): усе, що за
 * нього списано (usage і adjustment), повертається записом refund у поточному періоді; факт отримує status = refunded.
 * Один раз на факт.
 */
final readonly class RefundUsage
{
    public function __construct(private CreditBalances $balances) {}

    /**
     * @return int|null скільки кредитів повернуто; null — факту немає або його вже повернуто
     */
    public function handle(Connection $db, string $tenantId, string $provider, string $externalId, string $reason, CarbonImmutable $now): ?int
    {
        $event = UsageEvents::lock($db, $tenantId, $provider, $externalId);

        if (! $event instanceof stdClass || $event->status === UsageStatus::Refunded->value) {
            return null;
        }

        $kind = UsageKind::from((string) $event->kind);
        $charged = -UsageEvents::creditsSum($db, $tenantId, (string) $event->id);
        $balance = $this->balances->lock($db, $tenantId, $now);

        if ($charged > 0) {
            Ledger::addOnce($db, $tenantId, $balance->period, LedgerEntryType::Refund, $charged, "refund:{$provider}:{$externalId}", kind: $kind, usageEventId: (string) $event->id, note: $reason);
            $allowance = AllowanceRows::current($db, $tenantId, $now)?->settings;
            $this->balances->spend($db, $tenantId, $balance, -$charged, $kind, UsagePurpose::from((string) $event->purpose), UsageEvents::day($event), $allowance);
        }

        $db->table('usage_events')->where('tenant_id', $tenantId)->where('id', $event->id)->update([
            'status' => UsageStatus::Refunded->value,
            'updated_at' => CreditCalendar::moment($now),
        ]);

        return max($charged, 0);
    }
}

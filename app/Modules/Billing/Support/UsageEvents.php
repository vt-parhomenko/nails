<?php

namespace App\Modules\Billing\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Рядки usage_events для корекції й повернення: блокування факту й сума кредитів, уже списаних за нього.
 */
final class UsageEvents
{
    public static function lock(Connection $db, string $tenantId, string $provider, string $externalId): ?stdClass
    {
        $row = $db->table('usage_events')
            ->where('tenant_id', $tenantId)
            ->where('provider', $provider)
            ->where('external_id', $externalId)
            ->lockForUpdate()
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    /** Сума записів журналу за факт (від'ємна — списано). */
    public static function creditsSum(Connection $db, string $tenantId, string $usageEventId): int
    {
        return (int) $db->table('credit_ledger')
            ->where('tenant_id', $tenantId)
            ->where('usage_event_id', $usageEventId)
            ->sum('credits');
    }

    /** Доба виклику за Києвом. */
    public static function day(stdClass $event): string
    {
        return CreditCalendar::day(CarbonImmutable::parse((string) $event->created_at));
    }
}

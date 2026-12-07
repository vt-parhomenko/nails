<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Enums\UsageKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

/**
 * Запис у credit_ledger (append-only, арх. 4.9): лише вставка. Ключ ідемпотентності унікальний у тенанті; його повтор
 * означає повторну обробку того самого, і тоді нічого не вставляється.
 *
 * Ключі: grant:{period} (нарахування за період), grant:manual:{uuid} (credits:grant), expiry:{period},
 * usage:{provider}:{external_id}, adjust:{provider}:{external_id}, refund:{provider}:{external_id}.
 */
final class Ledger
{
    public const string SYSTEM = 'system';

    /**
     * @return bool чи вставлено (false — ключ уже був)
     */
    public static function add(
        Connection $db,
        string $tenantId,
        string $period,
        LedgerEntryType $type,
        int $credits,
        string $key,
        string $createdBy = self::SYSTEM,
        ?UsageKind $kind = null,
        ?string $usageEventId = null,
        ?string $note = null,
    ): bool {
        return $db->table('credit_ledger')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenantId,
            'period' => $period,
            'entry_type' => $type->value,
            'usage_kind' => $kind?->value,
            'credits' => $credits,
            'usage_event_id' => $usageEventId,
            'idempotency_key' => $key,
            'created_by' => mb_substr($createdBy, 0, 100),
            'note' => $note === null ? null : mb_substr($note, 0, 500),
            'created_at' => $db->raw('now()'),
        ]) === 1;
    }

    /** Те саме, але повтор ключа — помилка: він означав би, що баланс і журнал розійшлися. */
    public static function addOnce(
        Connection $db,
        string $tenantId,
        string $period,
        LedgerEntryType $type,
        int $credits,
        string $key,
        string $createdBy = self::SYSTEM,
        ?UsageKind $kind = null,
        ?string $usageEventId = null,
        ?string $note = null,
    ): void {
        if (! self::add($db, $tenantId, $period, $type, $credits, $key, $createdBy, $kind, $usageEventId, $note)) {
            throw new LogicException("Credit ledger key [{$key}] is already used for tenant [{$tenantId}].");
        }
    }

    public static function usageKey(string $provider, string $externalId): string
    {
        return "usage:{$provider}:{$externalId}";
    }
}

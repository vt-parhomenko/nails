<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Enums\SystemCostKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Витрата, що не належить тенанту (system_costs, арх. 4.1, 8.2): SMS з кодом входу, щоденна дельта ключів OpenRouter
 * nonprod і bench (openrouter:sync-key-usage, 1.5.2). Повтор того самого (kind, source_id) нічого не додає.
 */
final class RecordSystemCost
{
    /**
     * @return bool чи записано (false — такий source_id уже є)
     */
    public function handle(Connection $db, SystemCostKind $kind, int $costMicros, ?string $sourceId, ?string $note = null): bool
    {
        if ($costMicros < 0) {
            throw new InvalidArgumentException('A cost cannot be negative.');
        }

        return $db->table('system_costs')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'kind' => $kind->value,
            'cost_micros' => $costMicros,
            'source_id' => $sourceId,
            'note' => $note,
            'created_at' => $db->raw('now()'),
        ]) === 1;
    }
}

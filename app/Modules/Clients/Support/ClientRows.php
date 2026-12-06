<?php

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Exceptions\ClientNotFound;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Спільні кроки Actions клієнтів (арх. 4.5): блокування рядків. Рядки клієнтів блокуються в порядку id і після рядків
 * записів, якщо дія їх зачіпає (склейка, стирання) — той самий порядок, що в змінах записів (запис → клієнт → tenants).
 */
final class ClientRows
{
    /**
     * Живий (не склеєний і не стертий) клієнт тенанта під FOR UPDATE.
     *
     * @throws ClientNotFound
     */
    public static function lockLive(Connection $db, string $tenantId, string $clientId): stdClass
    {
        $row = $db->table('clients')
            ->where('tenant_id', $tenantId)
            ->where('id', $clientId)
            ->lockForUpdate()
            ->first();

        if ($row === null || ! self::isLive($row)) {
            throw new ClientNotFound($clientId);
        }

        return $row;
    }

    /**
     * Рядки клієнтів під FOR UPDATE у порядку id (без перевірки стану).
     *
     * @param  list<string>  $clientIds
     * @return array<string, stdClass> за id
     */
    public static function lockMany(Connection $db, string $tenantId, array $clientIds): array
    {
        $rows = [];

        foreach ($db->table('clients')->where('tenant_id', $tenantId)->whereIn('id', $clientIds)->orderBy('id')->lockForUpdate()->get() as $row) {
            $rows[(string) $row->id] = $row;
        }

        return $rows;
    }

    public static function isLive(stdClass $row): bool
    {
        return ($row->merged_into_id ?? null) === null && ($row->erased_at ?? null) === null;
    }
}

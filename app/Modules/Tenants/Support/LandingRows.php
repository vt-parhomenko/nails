<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Tenants\Data\LandingContent;
use Illuminate\Database\Connection;
use LogicException;
use stdClass;

/**
 * Рядок tenant_landing поточного тенанта (арх. 4.2). Рядок створюється з першою зміною; блокування рядка (FOR UPDATE)
 * серіалізує всі зміни лендінгу й портфоліо тенанта, зокрема ліміт 30 фото портфоліо.
 */
final class LandingRows
{
    /**
     * Рядок під FOR UPDATE; якщо його ще немає — створюється порожній.
     */
    public static function lock(Connection $db, string $tenantId): stdClass
    {
        $db->statement('insert into tenant_landing (tenant_id) values (?) on conflict (tenant_id) do nothing', [$tenantId]);

        return $db->table('tenant_landing')->where('tenant_id', $tenantId)->lockForUpdate()->first()
            ?? throw new LogicException('The landing row is not visible in the current transaction.');
    }

    public static function find(Connection $db, string $tenantId): ?stdClass
    {
        return $db->table('tenant_landing')->where('tenant_id', $tenantId)->first();
    }

    public static function draft(?stdClass $row): LandingContent
    {
        return self::decode($row->draft ?? null) ?? new LandingContent;
    }

    public static function published(?stdClass $row): ?LandingContent
    {
        return self::decode($row->published ?? null);
    }

    public static function encode(LandingContent $content): string
    {
        return json_encode($content->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function decode(mixed $json): ?LandingContent
    {
        if (! is_string($json)) {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) ? LandingContent::fromArray($data) : null;
    }
}

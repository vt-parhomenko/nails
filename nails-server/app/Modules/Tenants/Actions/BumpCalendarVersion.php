<?php

namespace App\Modules\Tenants\Actions;

use Illuminate\Database\Connection;
use LogicException;

/**
 * calendar_version++ тенанта (арх. 6.5): у тій самій транзакції, що й зміна записів, розкладу, правил чи послуг,
 * тож версія й дані комітяться разом. На версії тримається кеш доступності (1.2.4) і перезапит екранів (10.7).
 *
 * Працює на з'єднанні й у транзакції викликача під nails_app: RLS пропускає лише рядок поточного тенанта.
 * Рядок tenants блокується до кінця транзакції, тож викликати — наприкінці зміни, щоб блокування було коротким.
 */
final class BumpCalendarVersion
{
    public function handle(Connection $db, string $tenantId): int
    {
        $row = $db->selectOne(
            'update tenants set calendar_version = calendar_version + 1 where id = ? returning calendar_version',
            [$tenantId],
        );

        if (! is_object($row) || ! isset($row->calendar_version)) {
            throw new LogicException('The tenant row is not visible in the current transaction.');
        }

        return (int) $row->calendar_version;
    }
}

<?php

namespace App\Modules\Tenants\Actions;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Новий запис staff тенанта (арх. 4.2). Працює на з'єднанні й у транзакції викликача: tenant:create — pgsql_ops,
 * майбутній tenant:staff:add — pgsql під nails_app у TenantDb::run() (RLS перевірить tenant_id).
 */
final class AddStaff
{
    public function handle(Connection $db, string $tenantId, ?string $userId, string $displayName, int $position = 0): string
    {
        $id = (string) Str::uuid7();

        $db->table('staff')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'display_name' => $displayName,
            'position' => $position,
            'is_bookable' => true,
            'is_active' => true,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        return $id;
    }
}

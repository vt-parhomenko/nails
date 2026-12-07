<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Identity\Enums\MembershipStatus;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Активне членство користувача в тенанті з прив'язкою до запису staff (арх. 4.1).
 * Працює на з'єднанні й у транзакції викликача.
 */
final class GrantMembership
{
    public function handle(Connection $db, string $tenantId, string $userId, string $staffId, MembershipRole $role): string
    {
        $id = (string) Str::uuid7();

        $db->table('tenant_memberships')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'staff_id' => $staffId,
            'role' => $role->value,
            'status' => MembershipStatus::Active->value,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        return $id;
    }
}

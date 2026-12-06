<?php

namespace App\Platform\Tenancy\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Перевірка активного членства користувача в тенанті (арх. 5.5).
 *
 * Викликається вже всередині транзакції тенанта (tenant_memberships лежить під RLS).
 * Реалізацію реєструє модуль Identity (задачі 1.1.3, 1.1.8); до того діє DenyAllMemberships.
 */
interface MembershipResolver
{
    /**
     * @return string|null id активного членства або null, якщо доступу немає
     */
    public function activeMembershipId(string $tenantId, Authenticatable $user): ?string;
}

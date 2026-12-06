<?php

namespace App\Platform\Tenancy\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Перевірка активного членства користувача в тенанті (арх. 5.5).
 *
 * Викликається вже всередині транзакції тенанта. Сама таблиця tenant_memberships глобальна (арх. 4.1),
 * тож реалізація фільтрує за tenant_id і user_id явно.
 * Реалізацію реєструє модуль Identity (App\Modules\Identity\Support\ActiveMembershipResolver); без модуля
 * діє закрита заглушка DenyAllMemberships.
 */
interface MembershipResolver
{
    /**
     * @return string|null id активного членства або null, якщо доступу немає
     */
    public function activeMembershipId(string $tenantId, Authenticatable $user): ?string;
}

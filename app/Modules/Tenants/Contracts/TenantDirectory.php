<?php

namespace App\Modules\Tenants\Contracts;

use App\Modules\Tenants\Data\StaffMember;

/**
 * Тенант і його персонал для інших модулів (арх. 3.2, правило 2). Викликається в транзакції тенанта:
 * RLS і TenantScope показують лише поточного тенанта.
 */
interface TenantDirectory
{
    /**
     * Часовий пояс IANA тенанта (локальні дати й часи розкладу — у ньому, арх. 4.0) або null, якщо тенанта не видно.
     */
    public function timezone(string $tenantId): ?string;

    /**
     * Майстер або null, якщо його немає чи його видалено (soft delete).
     */
    public function staffMember(string $staffId): ?StaffMember;
}

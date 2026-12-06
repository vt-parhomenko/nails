<?php

namespace App\Platform\Tenancy\Contracts;

/**
 * Пошук тенанта за slug публічної сторінки (арх. 5.3, 5.5).
 *
 * Реалізація викликає SECURITY DEFINER-функцію tenant_id_by_slug() поза транзакцією тенанта
 * (задача 1.1.6, разом із 301 для старих slug). До того діє NoTenantSlugs.
 */
interface TenantSlugResolver
{
    /**
     * @return string|null tenant_id активного тенанта або null (404)
     */
    public function tenantIdForSlug(string $slug): ?string;
}

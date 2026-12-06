<?php

namespace App\Platform\Tenancy\Contracts;

/**
 * Пошук тенанта за slug публічної сторінки (арх. 5.3, 5.5).
 *
 * Реалізація (Tenants\Support\DatabaseTenantSlugResolver, задача 1.1.6) викликає SECURITY DEFINER-функцію
 * tenant_id_by_slug() поза транзакцією тенанта. Без модуля Tenants діє закрита заглушка NoTenantSlugs.
 * Старі slug і 301 (tenant_slug_history) — задача 1.3.1.
 */
interface TenantSlugResolver
{
    /**
     * @return string|null tenant_id активного тенанта або null (404)
     */
    public function tenantIdForSlug(string $slug): ?string;
}

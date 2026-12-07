<?php

namespace App\Platform\Tenancy\Contracts;

use App\Platform\Tenancy\ResolvedSlug;

/**
 * Пошук тенанта за slug публічної сторінки (арх. 5.3, 5.5).
 *
 * Реалізація (Tenants\Support\DatabaseTenantSlugResolver, задачі 1.1.6 і 1.3.1) викликає SECURITY DEFINER-функції
 * tenant_id_by_slug() і tenant_current_slug() поза транзакцією тенанта. Без модуля Tenants діє закрита заглушка
 * NoTenantSlugs.
 */
interface TenantSlugResolver
{
    /**
     * Лише за поточним slug (консоль оператора).
     *
     * @return string|null tenant_id активного тенанта або null (404)
     */
    public function tenantIdForSlug(string $slug): ?string;

    /**
     * За поточним або старим slug (tenant_slug_history): тенант і його поточний slug; null — 404.
     */
    public function resolve(string $slug): ?ResolvedSlug;
}

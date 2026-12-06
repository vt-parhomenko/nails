<?php

namespace App\Platform\Tenancy\Support;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\ResolvedSlug;

/**
 * Закрита заглушка ядра тенантності: жоден slug не знайдено (404). Модуль Tenants замінює її справжнім
 * пошуком через tenant_id_by_slug() (DatabaseTenantSlugResolver, задача 1.1.6).
 */
final class NoTenantSlugs implements TenantSlugResolver
{
    public function tenantIdForSlug(string $slug): ?string
    {
        return null;
    }

    public function resolve(string $slug): ?ResolvedSlug
    {
        return null;
    }
}

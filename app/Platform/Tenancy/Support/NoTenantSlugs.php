<?php

namespace App\Platform\Tenancy\Support;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;

/**
 * Заглушка за замовчуванням: жоден slug не знайдено (404), доки задача 1.1.6 не додасть
 * tenant_id_by_slug() і справжній резолвер.
 */
final class NoTenantSlugs implements TenantSlugResolver
{
    public function tenantIdForSlug(string $slug): ?string
    {
        return null;
    }
}

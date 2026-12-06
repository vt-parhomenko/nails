<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;

/**
 * Slug → tenant_id; замінник tenant_id_by_slug() (задача 1.1.6).
 */
final readonly class FakeSlugs implements TenantSlugResolver
{
    /**
     * @param  array<string, string>  $slugs
     */
    public function __construct(private array $slugs) {}

    public function tenantIdForSlug(string $slug): ?string
    {
        return $this->slugs[$slug] ?? null;
    }
}

<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\ResolvedSlug;

/**
 * Slug → tenant_id; замінник tenant_id_by_slug() (задача 1.1.6). Старих slug не знає.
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

    public function resolve(string $slug): ?ResolvedSlug
    {
        $tenantId = $this->tenantIdForSlug($slug);

        return $tenantId === null ? null : new ResolvedSlug($tenantId, $slug);
    }
}

<?php

namespace App\Platform\Tenancy;

/**
 * Тенант публічної сторінки за slug (TenantSlugResolver::resolve()): id і поточний slug тенанта. Якщо запитаний slug
 * старий (tenant_slug_history, задача 1.3.1), поточний від нього відрізняється — сторінки віддають 301 на нього.
 */
final readonly class ResolvedSlug
{
    public function __construct(
        public string $tenantId,
        public string $currentSlug,
    ) {}

    public function isCurrent(string $slug): bool
    {
        return $slug === $this->currentSlug;
    }
}

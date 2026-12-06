<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Contracts\TenantScopedToken;

/**
 * Токен із tenant_id — замінник моделі PAT Sanctum (з'явиться в 1.1.3/1.1.8).
 */
final readonly class FakeToken implements TenantScopedToken
{
    public function __construct(private ?string $tenantId) {}

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }
}

<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Contracts\TenantScopedToken;

/**
 * Токен із tenant_id — легкий замінник моделі PAT (App\Modules\Identity\Models\PersonalAccessToken) для тестів middleware.
 */
final readonly class FakeToken implements TenantScopedToken
{
    public function __construct(private ?string $tenantId) {}

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }
}

<?php

namespace App\Platform\Tenancy\Contracts;

/**
 * Токен доступу, виданий для конкретного тенанта (personal_access_tokens.tenant_id, арх. 5.5, 7.3).
 * Реалізує власна модель PAT Sanctum (App\Modules\Identity\Models\PersonalAccessToken).
 */
interface TenantScopedToken
{
    public function tenantId(): ?string;
}

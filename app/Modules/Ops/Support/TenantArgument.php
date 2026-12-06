<?php

namespace App\Modules\Ops\Support;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;

/**
 * Аргумент {tenant} тенантних команд оператора (арх. 14.7): id тенанта (будь-якого статусу) або slug активного
 * тенанта (tenant_id_by_slug(), арх. 5.3). Під nails_app, без pgsql_ops: тенант за id перевіряється в його ж
 * транзакції (RLS показує рядок лише свого тенанта).
 */
final readonly class TenantArgument
{
    public function __construct(
        private TenantSlugResolver $slugs,
        private TenantDb $tenantDb,
        private TenantDirectory $tenants,
    ) {}

    public function resolve(string $value): ?string
    {
        $value = trim($value);

        if (TenantContext::isValidId(strtolower($value))) {
            $tenantId = strtolower($value);

            return $this->tenantDb->run($tenantId, fn (): bool => $this->tenants->timezone($tenantId) !== null)
                ? $tenantId
                : null;
        }

        return $this->slugs->tenantIdForSlug($value);
    }
}

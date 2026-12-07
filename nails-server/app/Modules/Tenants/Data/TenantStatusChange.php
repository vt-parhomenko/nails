<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Tenants\Enums\TenantStatus;

/**
 * Підсумок tenant:suspend|resume (арх. 14.7): тенант і чи змінився його статус.
 */
final readonly class TenantStatusChange
{
    public function __construct(
        public string $tenantId,
        public string $slug,
        public TenantStatus $status,
        public bool $changed,
    ) {}
}

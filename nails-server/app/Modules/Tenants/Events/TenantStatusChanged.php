<?php

namespace App\Modules\Tenants\Events;

use App\Modules\Tenants\Enums\TenantStatus;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Тенанта призупинено чи відновлено (tenant:suspend|resume, арх. 14.7). Після коміту — purge усіх публічних сторінок
 * тенанта: призупинений тенант не знаходиться за slug (404), а кешований HTML лишався б на edge.
 */
final readonly class TenantStatusChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $slug,
        public TenantStatus $status,
    ) {}
}

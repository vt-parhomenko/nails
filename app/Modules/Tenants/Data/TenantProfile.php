<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Tenants\Enums\TenantMode;

/**
 * Тенант для інших модулів (GET /me, форматування часу й грошей у відповідях API, арх. 7.1).
 * show_in_catalog сюди свідомо не входить: API майстра його не віддає (арх. 4.2, 7.4).
 */
final readonly class TenantProfile
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $name,
        public TenantMode $mode,
        public string $timezone,
        public string $currency,
        public int $calendarVersion,
    ) {}
}

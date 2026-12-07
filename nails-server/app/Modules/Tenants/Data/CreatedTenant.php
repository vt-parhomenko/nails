<?php

namespace App\Modules\Tenants\Data;

/**
 * Результат tenant:create: ідентифікатори створеного тенанта, власника, його запису staff і членства.
 */
final readonly class CreatedTenant
{
    public function __construct(
        public string $tenantId,
        public string $ownerUserId,
        public bool $ownerCreated,
        public string $staffId,
        public string $membershipId,
        public string $scheduleValidFrom,
    ) {}
}

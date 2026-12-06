<?php

namespace App\Modules\Catalog\Contracts;

use App\Modules\Catalog\Data\ServiceDetails;

/**
 * Послуги поточного тенанта для інших модулів (арх. 3.2, правило 2). Викликається в транзакції тенанта.
 */
interface ServiceDirectory
{
    /**
     * Послуга або null, якщо її немає чи її видалено (soft delete).
     */
    public function find(string $serviceId): ?ServiceDetails;
}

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

    /**
     * Послуги, на які клієнт може записатися сам (ServiceDetails::canBeBookedByClients(): активні, не додаткові,
     * дозволені для онлайн-запису), у порядку position, потім назви. Для картки послуг сторінки запису (арх. 11.4).
     *
     * @return list<ServiceDetails>
     */
    public function bookableByClients(): array;
}

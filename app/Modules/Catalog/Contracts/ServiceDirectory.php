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
     * Послуга так, як її виконує майстер (serviceSpec, арх. 6.1): ціна й тривалість — з перевизначення майстра
     * (staff_services), якщо воно є, інакше з послуги. null — послуги немає, її видалено або майстер її не виконує
     * (is_enabled = false). Нова послуга, для якої перевизначень ще немає, доступна всім майстрам.
     */
    public function forStaff(string $serviceId, string $staffId): ?ServiceDetails;

    /**
     * Послуги, на які клієнт може записатися сам (ServiceDetails::canBeBookedByClients(): активні, не додаткові,
     * дозволені для онлайн-запису), у порядку position, потім назви. Для картки послуг сторінки запису (арх. 11.4).
     *
     * @return list<ServiceDetails>
     */
    public function bookableByClients(): array;
}

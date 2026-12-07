<?php

namespace App\Modules\Catalog\Contracts;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Data\ServiceSpokenNames;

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
     * forStaff() для кількох послуг і майстрів двома запитами (вибір клієнта й «будь-який майстер», арх. 6.1, 6.4).
     * Немає ключа послуги в майстра — послуги немає, її видалено або майстер її не виконує.
     *
     * @param  list<string>  $serviceIds
     * @param  list<string>  $staffIds
     * @return array<string, array<string, ServiceDetails>> майстер → послуга → як її виконує цей майстер
     */
    public function forStaffMembers(array $serviceIds, array $staffIds): array;

    /**
     * Додаткові послуги, які можна обрати до основної послуги чи комбо (service_addons), за position.
     * Для додаткової послуги чи невідомого id — порожній список.
     *
     * @return list<string>
     */
    public function addonIdsFor(string $serviceId): array;

    /**
     * addonIdsFor() для кількох послуг одним запитом (картки сторінки запису, арх. 11.4). Послуга без додаткових —
     * порожній список.
     *
     * @param  list<string>  $serviceIds
     * @return array<string, list<string>> послуга → додаткові за position
     */
    public function addonIdsForMany(array $serviceIds): array;

    /**
     * Складові комбо (service_combo_items) за position; для послуги, що не є комбо, — порожній список.
     *
     * @return list<string>
     */
    public function comboItemIds(string $comboServiceId): array;

    /**
     * comboItemIds() для кількох комбо одним запитом (бейдж знижки комбо на сторінці запису, арх. 11.4).
     *
     * @param  list<string>  $comboServiceIds
     * @return array<string, list<string>> комбо → складові за position
     */
    public function comboItemIdsForMany(array $comboServiceIds): array;

    /**
     * Додаткові послуги, які клієнт може обрати сам (активні, дозволені для онлайн-запису), у порядку position,
     * потім назви. Для чипів додаткових послуг сторінки запису (арх. 11.4).
     *
     * @return list<ServiceDetails>
     */
    public function addonsBookableByClients(): array;

    /**
     * Послуги, на які клієнт може записатися сам (ServiceDetails::canBeBookedByClients(): активні, не додаткові,
     * дозволені для онлайн-запису), у порядку position, потім назви. Для картки послуг сторінки запису (арх. 11.4).
     *
     * @return list<ServiceDetails>
     */
    public function bookableByClients(): array;

    /**
     * Послуги, які можна обрати основними (активні основні й комбо, без додаткових) — з онлайн-записом і без, у
     * порядку position, потім назви. Для еталонної послуги сітки слотів дня (задача 1.4.13, арх. 7.24).
     *
     * @return list<ServiceDetails>
     */
    public function mainServices(): array;

    /**
     * Усі активні послуги тенанта (основні, комбо й додаткові) у порядку position, потім назви — каталог у промпті
     * агента майстра й інструмент get_services (задача 1.5.5, арх. 8.5.2–8.5.3).
     *
     * @return list<ServiceDetails>
     */
    public function activeServices(): array;

    /**
     * Активні послуги (усіх видів) з розмовними назвами й синонімами довідника, у порядку position, потім назви — для
     * словника розпізнавання мовлення (арх. 8.3, задача 1.5.3).
     *
     * @return list<ServiceSpokenNames>
     */
    public function spokenNames(): array;
}

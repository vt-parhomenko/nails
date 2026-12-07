<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\Data\BookingTarget;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Exceptions\InvalidSelection;

/**
 * Перевірка вибору послуг і майстра перед показом вікон і записом (арх. 6.1, 6.4) — одна для сторінки запису,
 * публічного запису й API майстра. Викликається в транзакції тенанта.
 */
interface BookingTargets
{
    /**
     * - Послуга — основна чи комбо, активна; для CLIENT ще й дозволена для онлайн-запису.
     * - Додаткові — лише з service_addons цієї послуги, активні; для CLIENT — дозволені онлайн.
     * - Майстер вказаний — активний (для CLIENT ще й приймає онлайн-запис) і виконує весь вибір (staff_services;
     *   для комбо — і кожну складову).
     * - Майстра не вказано: для STAFF — «будь-який»; для CLIENT — єдиний майстер, що приймає онлайн-запис (соло), а
     *   якщо таких кілька — «будь-який вільний», коли тенант у режимі studio і allow_any_staff увімкнено хоча б на
     *   одну дату $from–$to (на інших датах «будь-якого» вікон немає); інакше треба обрати майстра.
     *
     * @param  list<string>  $addonIds
     *
     * @throws InvalidSelection
     */
    public function resolve(Audience $audience, string $serviceId, array $addonIds, ?string $staffId, string $from, string $to): BookingTarget;
}

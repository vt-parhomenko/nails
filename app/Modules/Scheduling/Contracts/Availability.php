<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;

/**
 * Вільні вікна для інших модулів (арх. 3.2, правило 2; алгоритм — арх. 6.2–6.4): повторна перевірка слоту під lock,
 * вибір майстра для «будь-якого» і альтернативи при 409 (Booking). Викликається в транзакції тенанта; рахується з БД
 * без кешу. Вибір послуг і майстра перевіряє BookingTargets: тут невідповідний вибір дає порожній список.
 */
interface Availability
{
    /**
     * Майстри, яких рушій розгляне для запиту, у порядку staff.position: вказаний майстер (якщо він може) або для
     * «будь-якого» — усі активні, що виконують вибір (для CLIENT — ще й приймають онлайн-запис). Запис бере на них
     * advisory-lock до перевірки (арх. 6.5, крок 4), а потім перевіряє запитом, обмеженим ними (restrictedTo()).
     *
     * @return list<string>
     */
    public function candidates(AvailabilityQuery $query): array;

    /**
     * @return list<DaySlots> по днях діапазону за зростанням дати
     */
    public function slots(AvailabilityQuery $query): array;
}

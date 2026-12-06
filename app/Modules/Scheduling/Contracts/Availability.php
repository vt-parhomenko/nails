<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;

/**
 * Вільні вікна для інших модулів (арх. 3.2, правило 2; алгоритм — арх. 6.2, 6.7): показ вікон, повторна перевірка
 * слоту під lock і альтернативи при 409 (Booking). Викликається в транзакції тенанта; рахується з БД без кешу.
 */
interface Availability
{
    /**
     * @return list<DaySlots> по днях діапазону за зростанням дати
     */
    public function slots(AvailabilityQuery $query): array;
}

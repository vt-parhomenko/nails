<?php

namespace App\Modules\Booking\Contracts;

use App\Modules\Booking\Data\CalendarAppointment;
use Carbon\CarbonImmutable;

/**
 * Записи майстрів для календаря (модуль Scheduling, арх. 3.2, правило 2). Викликається в транзакції тенанта.
 */
interface StaffAppointments
{
    /**
     * Записи цих майстрів, що починаються в [$from, $to), крім скасованих і відхилених, за зростанням початку.
     *
     * @param  list<string>  $staffIds
     * @return list<CalendarAppointment>
     */
    public function startingBetween(array $staffIds, CarbonImmutable $from, CarbonImmutable $to): array;
}

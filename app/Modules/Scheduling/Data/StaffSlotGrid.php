<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\OnlineBooking;

/**
 * Сітка слотів одного майстра на період (GET /api/v1/calendar/slots, задача 1.4.13, арх. 7.24): еталонна послуга,
 * для якої пораховано слоти, стан онлайн-запису й дні.
 */
final readonly class StaffSlotGrid
{
    /**
     * @param  list<SlotGridDay>  $days  кожна дата періоду за зростанням
     */
    public function __construct(
        public string $staffId,
        public OnlineBooking $onlineBooking,
        /** null — рахувати нема для чого: майстер не виконує обраної послуги чи жодної активної основної послуги. */
        public ?GridService $service,
        public array $days,
    ) {}
}

<?php

namespace App\Modules\Scheduling\Data;

use Carbon\CarbonImmutable;

/**
 * Вільні вікна майстра на одну локальну дату тенанта: моменти початку в UTC за зростанням.
 * Порожній список — день у діапазоні, але вікон немає (вихідний, усе зайнято, мінімальний час).
 */
final readonly class DaySlots
{
    /**
     * @param  list<CarbonImmutable>  $starts
     */
    public function __construct(
        public string $date,
        public string $staffId,
        public ServiceSpec $spec,
        public array $starts,
    ) {}
}

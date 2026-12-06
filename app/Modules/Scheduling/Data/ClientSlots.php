<?php

namespace App\Modules\Scheduling\Data;

use Carbon\CarbonImmutable;

/**
 * Вільні вікна дня для клієнта (GET /api/public/v1/{slug}/availability/slots, арх. 7.5): моменти початку в UTC
 * за зростанням і тривалість запису (кінець вікна = початок + durationMin).
 */
final readonly class ClientSlots
{
    /**
     * @param  list<CarbonImmutable>  $starts
     */
    public function __construct(
        public string $serviceId,
        public string $staffId,
        public string $timezone,
        public string $date,
        public int $durationMin,
        public int $priceAmount,
        public string $currency,
        public array $starts,
    ) {}
}

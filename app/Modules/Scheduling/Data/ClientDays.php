<?php

namespace App\Modules\Scheduling\Data;

/**
 * Дні з вільними вікнами для календаря сторінки запису (GET /api/public/v1/{slug}/availability/days, арх. 7.5).
 */
final readonly class ClientDays
{
    /**
     * @param  list<string>  $addonIds
     * @param  list<string>  $dates  локальні дати тенанта Y-m-d за зростанням, де є хоча б одне вікно
     */
    public function __construct(
        public string $serviceId,
        public array $addonIds,
        /** null — «будь-який вільний майстер» (арх. 6.4). */
        public ?string $staffId,
        public string $timezone,
        public string $from,
        public string $to,
        public array $dates,
    ) {}
}

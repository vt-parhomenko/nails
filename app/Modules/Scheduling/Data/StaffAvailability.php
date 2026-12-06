<?php

namespace App\Modules\Scheduling\Data;

/**
 * Вільні вікна для майстра (GET /api/v1/availability, арх. 7.4): аудиторія STAFF — уся сітка з прапорцем
 * recommended, вибір і кандидати з їхніми тривалістю й ціною.
 */
final readonly class StaffAvailability
{
    /**
     * @param  list<string>  $addonIds
     * @param  array<string, ServiceSpec>  $specs  кандидат → serviceSpec (тривалість і ціна від дати не залежать)
     * @param  list<DaySlots>  $days
     */
    public function __construct(
        public string $serviceId,
        public array $addonIds,
        /** null — «будь-який майстер». */
        public ?string $staffId,
        public string $timezone,
        public string $currency,
        public string $from,
        public string $to,
        public array $specs,
        public array $days,
    ) {}
}

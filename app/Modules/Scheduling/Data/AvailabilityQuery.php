<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\Audience;
use Carbon\CarbonImmutable;

/**
 * Запит вільних вікон (арх. 6.2): один майстер, одна основна послуга, діапазон локальних дат тенанта
 * (Y-m-d, включно). now передається явно — від нього рахуються мінімальний час і горизонт.
 */
final readonly class AvailabilityQuery
{
    public function __construct(
        public string $staffId,
        public string $serviceId,
        public string $from,
        public string $to,
        public Audience $audience,
        public CarbonImmutable $now,
    ) {}
}

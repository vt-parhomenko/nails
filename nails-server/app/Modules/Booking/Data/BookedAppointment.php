<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;

/**
 * Результат публічного запису для відповіді 201 (арх. 7.5, 11.4 «Готово»).
 */
final readonly class BookedAppointment
{
    /**
     * @param  list<array{id: string, name: string}>  $addons  обрані додаткові послуги
     */
    public function __construct(
        public string $publicId,
        public AppointmentStatus $status,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public string $timezone,
        public string $staffId,
        public string $staffName,
        public string $serviceId,
        public string $serviceName,
        public array $addons,
        public int $durationMin,
        public int $priceAmount,
        public string $currency,
        public string $manageCode,
    ) {}
}

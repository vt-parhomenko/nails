<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;

/**
 * Запис для календаря (GET /api/v1/calendar, арх. 7.4, 10.7): лише те, що потрібно для таймлайну дня й тижня.
 * clientName — ім'я клієнта, як його записав майстер, або ім'я з форми запису, якщо клієнта не видно.
 */
final readonly class CalendarAppointment
{
    /**
     * @param  list<string>  $serviceNames  назви позицій запису за порядком
     */
    public function __construct(
        public string $id,
        public string $staffId,
        public AppointmentStatus $status,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public int $bufferBeforeMin,
        public int $bufferAfterMin,
        public string $clientName,
        public array $serviceNames,
    ) {}
}

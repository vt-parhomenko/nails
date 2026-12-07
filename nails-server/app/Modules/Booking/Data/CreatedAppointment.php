<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Catalog\Data\ServiceDetails;
use Carbon\CarbonImmutable;

/**
 * Створений запис (результат CreateAppointment). manageCode — відкритий 12-символьний код посилання /b/{code};
 * у БД лише його SHA-256 (арх. 4.6, 11.5), тож показати його можна тільки зараз.
 */
final readonly class CreatedAppointment
{
    /**
     * @param  list<ServiceDetails>  $services  позиції запису так, як їх виконує майстер: основна чи комбо, далі додаткові
     */
    public function __construct(
        public string $id,
        public string $publicId,
        /** Майстер запису: вказаний або призначений для «будь-якого» (арх. 6.4). */
        public string $staffId,
        public array $services,
        public AppointmentStatus $status,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public int $durationMin,
        public int $priceAmount,
        public string $manageCode,
        public int $calendarVersion,
    ) {}
}

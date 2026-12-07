<?php

namespace App\Modules\Booking\Data;

use Carbon\CarbonImmutable;

/**
 * Останній візит і найближчий запис клієнта серед записів, які бачить учасник (find_clients агента майстра, задача
 * 1.5.5, арх. 8.5.3): «Надія Коваль — 20.11 · манікюр», «найближчий запис — пн 12:00».
 */
final readonly class ClientVisitDigest
{
    /**
     * @param  list<string>  $lastServiceNames  позиції останнього виконаного запису
     */
    public function __construct(
        public string $clientId,
        public ?CarbonImmutable $lastVisitAt,
        public array $lastServiceNames,
        public ?string $lastServiceId,
        public ?CarbonImmutable $nextStartsAt,
        public ?string $nextAppointmentId,
    ) {}
}

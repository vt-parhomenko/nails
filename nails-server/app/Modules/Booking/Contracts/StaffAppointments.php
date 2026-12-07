<?php

namespace App\Modules\Booking\Contracts;

use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Booking\Data\CalendarAppointment;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;

/**
 * Записи майстрів для календаря й вікон (модуль Scheduling, арх. 3.2, правило 2). Викликається в транзакції тенанта.
 */
interface StaffAppointments
{
    /**
     * Записи цих майстрів, що починаються в [$from, $to), крім скасованих і відхилених, за зростанням початку.
     *
     * @param  list<string>  $staffIds
     * @return list<CalendarAppointment>
     */
    public function startingBetween(array $staffIds, CarbonImmutable $from, CarbonImmutable $to): array;

    /** Чи є запис $appointmentId (у будь-якому статусі) і чи видно його учаснику (скоуп VisibleToActor, арх. 7.21). */
    public function isVisibleTo(Member $member, string $appointmentId): bool;

    /**
     * Записи, видимі учаснику (VisibleToActor: власник — усі, майстер студії — свої), за вибіркою — для інструментів
     * агента майстра (задача 1.5.5, арх. 8.5.3). Будь-який статус, якщо статусів не задано.
     *
     * @return list<AppointmentDigest>
     */
    public function digests(Member $member, AppointmentDigestQuery $query): array;

    /** Запис за id, якщо учасник його бачить (будь-який статус), — для ref запису агента; інакше null. */
    public function digest(Member $member, string $appointmentId): ?AppointmentDigest;

    /**
     * Записи за id, які учасник бачить (будь-який статус), — для рядків журналу дій (GET /action-log, задача 1.6.6):
     * невидимих чи неіснуючих у результаті немає.
     *
     * @param  list<string>  $appointmentIds
     * @return array<string, AppointmentDigest> за id запису
     */
    public function digestsOf(Member $member, array $appointmentIds): array;
}

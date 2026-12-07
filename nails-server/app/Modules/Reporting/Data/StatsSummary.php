<?php

namespace App\Modules\Reporting\Data;

use App\Modules\Booking\Data\AppointmentStats;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\LocalDateRange;

/**
 * Статистика за період (GET /stats/summary, арх. 7.4, задача 1.2.10): агрегати записів з модуля Booking, пояс
 * і валюта тенанта, похідні показники. Гроші — копійки.
 */
final readonly class StatsSummary
{
    /** Скасування клієнтом: на сторінці запису, в Mini App чи через клієнтського агента. */
    public const array CLIENT_ACTORS = [ActorKind::ClientWeb, ActorKind::ClientTgApp, ActorKind::ClientAgent];

    /** Скасування майстром: у застосунку чи адмінці або голосовим агентом за підтвердженим планом. */
    public const array STAFF_ACTORS = [ActorKind::Staff, ActorKind::MasterAgent];

    public function __construct(
        public LocalDateRange $range,
        /** Майстер, за яким рахували; null — усі майстри тенанта. */
        public ?string $staffId,
        public string $timezone,
        public string $currency,
        public AppointmentStats $appointments,
    ) {}

    public function completed(): int
    {
        return $this->appointments->count(AppointmentStatus::Completed);
    }

    /** Середній чек виконаного запису, округлений до копійки; null — виконаних записів немає. */
    public function averageCheckAmount(): ?int
    {
        $completed = $this->completed();

        return $completed === 0 ? null : (int) round($this->appointments->revenueAmount / $completed);
    }

    /**
     * Скасовані записи, скасування яких зробив хтось із $actors.
     *
     * @param  list<ActorKind>  $actors
     */
    public function cancelledBy(array $actors): int
    {
        return $this->appointments->cancelledBy($actors);
    }

    /** Скасування системою, оператором або без відомого актора: усі скасовані, крім клієнтських і майстрових. */
    public function cancelledByOthers(): int
    {
        return $this->appointments->count(AppointmentStatus::Cancelled)
            - $this->cancelledBy(self::CLIENT_ACTORS)
            - $this->cancelledBy(self::STAFF_ACTORS);
    }
}

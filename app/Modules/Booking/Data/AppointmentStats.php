<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentStatus;
use App\Platform\Audit\ActorKind;

/**
 * Агрегати записів за період (Booking\Contracts\AppointmentStatistics, задача 1.2.10). Гроші — копійки.
 *
 * - byStatus — кількість записів кожного статусу (усі статуси, зокрема нулі);
 * - cancelledBy — скасовані за актором (appointments.cancelled_by), від найчастішого, без нулів; скасування без актора
 *   тут немає, але воно входить у кількість статусу cancelled;
 * - revenueAmount — Σ final_price_amount виконаних записів (для виконаного запису без суми — його total_price_amount);
 * - topServices — послуги виконаних записів, від найчастішої;
 * - sources — усі записи періоду за source і referral_src, від найчастішого;
 * - клієнти — ті, хто має візит у періоді (запис, крім скасованого й відхиленого); повторний — якщо візит до того ж
 *   майстра (або до будь-кого, коли майстра не задано) був і раніше за період, інакше новий.
 */
final readonly class AppointmentStats
{
    /**
     * @param  array<value-of<AppointmentStatus>, int>  $byStatus
     * @param  list<ActorCancellations>  $cancelledBy
     * @param  list<ServiceUsage>  $topServices
     * @param  list<SourceUsage>  $sources
     */
    public function __construct(
        public array $byStatus,
        public array $cancelledBy,
        public int $revenueAmount,
        public array $topServices,
        public array $sources,
        public int $clients,
        public int $newClients,
        public int $returningClients,
    ) {}

    public function count(AppointmentStatus $status): int
    {
        return $this->byStatus[$status->value] ?? 0;
    }

    /**
     * Скільки записів скасував хтось із $actors.
     *
     * @param  list<ActorKind>  $actors
     */
    public function cancelledBy(array $actors): int
    {
        $count = 0;

        foreach ($this->cancelledBy as $row) {
            if (in_array($row->actor, $actors, true)) {
                $count += $row->appointments;
            }
        }

        return $count;
    }

    /** Усі записи періоду в будь-якому статусі. */
    public function total(): int
    {
        return array_sum($this->byStatus);
    }
}

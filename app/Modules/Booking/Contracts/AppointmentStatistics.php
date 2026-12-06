<?php

namespace App\Modules\Booking\Contracts;

use App\Modules\Booking\Data\AppointmentStats;
use Carbon\CarbonImmutable;

/**
 * Агрегати записів для статистики (модуль Reporting, арх. 3.2, правило 2; 7.4, задача 1.2.10). Викликається
 * в транзакції тенанта: TenantScope і RLS обмежують усе поточним тенантом.
 */
interface AppointmentStatistics
{
    /**
     * Записи, що починаються в [$from, $to), — усього майстра $staffId або всіх майстрів (null). Період прив'язано
     * до часу візиту (starts_at) для всіх показників: статуси, скасування, виручка, послуги, джерела й клієнти.
     *
     * @param  int  $topServices  скільки послуг віддати в topServices
     */
    public function summary(CarbonImmutable $from, CarbonImmutable $to, ?string $staffId, int $topServices): AppointmentStats;
}

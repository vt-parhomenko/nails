<?php

namespace App\Modules\Booking\Contracts;

use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Зайнятість майстрів для алгоритму вільних слотів (арх. 6.2): occupied активних записів (pending, confirmed),
 * тобто час запису разом з його буферами. Викликається в транзакції тенанта (TenantDb).
 */
interface StaffOccupancy
{
    /**
     * Проміжки occupied кожного з майстрів, що перетинаються з [$from, $to), за зростанням початку. Запис
     * $excludeAppointmentId (перенесення, арх. 6.2) не рахується. Майстер без записів — порожній список.
     *
     * @param  list<string>  $staffIds
     * @return array<string, list<TimeRange>> майстер → зайнятості
     */
    public function occupied(array $staffIds, CarbonImmutable $from, CarbonImmutable $to, ?string $excludeAppointmentId = null): array;
}

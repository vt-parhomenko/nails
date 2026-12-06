<?php

namespace App\Modules\Booking\Contracts;

use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Зайнятість майстра для алгоритму вільних слотів (арх. 6.2): occupied активних записів (pending, confirmed),
 * тобто час запису разом з його буферами. Викликається в транзакції тенанта (TenantDb).
 */
interface StaffOccupancy
{
    /**
     * Проміжки occupied, що перетинаються з [$from, $to), за зростанням початку.
     *
     * @return list<TimeRange>
     */
    public function occupied(string $staffId, CarbonImmutable $from, CarbonImmutable $to): array;
}

<?php

namespace App\Modules\Scheduling\Exceptions;

use RuntimeException;

/**
 * Періоду правил запису немає в поточному тенанті (немає, чужий чи вже видалений). HTTP-шар — 404.
 */
final class BookingRulesPeriodNotFound extends RuntimeException
{
    public function __construct(public readonly string $periodId)
    {
        parent::__construct("Booking rules period [{$periodId}] is not found.");
    }
}

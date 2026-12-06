<?php

namespace App\Modules\Booking\Exceptions;

use RuntimeException;

/**
 * Майстер ставить запис (чи переносить його) поза робочим часом без явного підтвердження (арх. 6.1, 6.5) —
 * HTTP-шар відповідає 422 outside_hours_confirmation_required; повтор з outside_hours = true проходить.
 */
final class OutsideWorkingHours extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The appointment is outside the working hours and needs an explicit confirmation.');
    }
}

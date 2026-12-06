<?php

namespace App\Modules\Booking\Exceptions;

use App\Modules\Booking\Enums\RestoreRejection;
use RuntimeException;

/**
 * Скасований запис не повернуто (RestoreAppointment, арх. 4.6): причина — RestoreRejection. План відкату агента
 * (1.5.6) показує це як undo_conflict.
 */
final class RestoreRejected extends RuntimeException
{
    public function __construct(public readonly RestoreRejection $reason)
    {
        parent::__construct("The appointment cannot be restored: {$reason->value}.");
    }
}

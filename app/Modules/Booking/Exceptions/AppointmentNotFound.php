<?php

namespace App\Modules\Booking\Exceptions;

use RuntimeException;

/**
 * Запису немає серед записів тенанта (або його не видно цьому учаснику студії) — HTTP-шар відповідає 404.
 */
final class AppointmentNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The appointment is not found.');
    }
}

<?php

namespace App\Modules\Scheduling\Exceptions;

use RuntimeException;

/**
 * Винятку розкладу немає серед винятків цього майстра в поточному тенанті (немає, чужий чи вже видалений).
 * HTTP-шар — 404.
 */
final class ScheduleExceptionNotFound extends RuntimeException
{
    public function __construct(public readonly string $exceptionId)
    {
        parent::__construct("Schedule exception [{$exceptionId}] is not found.");
    }
}

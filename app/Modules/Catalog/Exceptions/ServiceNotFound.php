<?php

namespace App\Modules\Catalog\Exceptions;

use RuntimeException;

/**
 * Послуги немає серед живих послуг поточного тенанта (немає, чужа чи видалена). HTTP-шар — 404.
 */
final class ServiceNotFound extends RuntimeException
{
    public function __construct(public readonly string $serviceId)
    {
        parent::__construct("Service [{$serviceId}] is not found.");
    }
}

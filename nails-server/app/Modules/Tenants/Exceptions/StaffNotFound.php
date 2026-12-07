<?php

namespace App\Modules\Tenants\Exceptions;

use RuntimeException;

/**
 * Майстра немає серед живих (не видалених) майстрів поточного тенанта. HTTP-шар — 404.
 */
final class StaffNotFound extends RuntimeException
{
    public function __construct(public readonly string $staffId)
    {
        parent::__construct("Staff [{$staffId}] is not found.");
    }
}

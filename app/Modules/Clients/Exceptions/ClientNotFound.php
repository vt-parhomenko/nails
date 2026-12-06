<?php

namespace App\Modules\Clients\Exceptions;

use RuntimeException;

/**
 * Клієнта немає серед живих (не склеєних і не стертих) клієнтів поточного тенанта чи учасник його не бачить.
 * HTTP-шар — 404.
 */
final class ClientNotFound extends RuntimeException
{
    public function __construct(public readonly string $clientId)
    {
        parent::__construct("Client [{$clientId}] is not found.");
    }
}

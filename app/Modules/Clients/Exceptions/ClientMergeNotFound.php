<?php

namespace App\Modules\Clients\Exceptions;

use RuntimeException;

/**
 * Склейки немає серед склейок поточного тенанта. HTTP-шар — 404.
 */
final class ClientMergeNotFound extends RuntimeException
{
    public function __construct(public readonly string $mergeId)
    {
        parent::__construct("Client merge [{$mergeId}] is not found.");
    }
}

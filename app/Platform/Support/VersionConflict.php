<?php

namespace App\Platform\Support;

use RuntimeException;

/**
 * Оптимістичне блокування (арх. 4.0, 7.1): версія сутності вже не та, яку бачив той, хто її змінює. Кидає Action;
 * HTTP-шар перетворює на 412 version_mismatch (Platform\Http\Problems\VersionMismatch), агент — на plan_stale.
 */
final class VersionConflict extends RuntimeException
{
    public function __construct(string $entity, public readonly int $expected, public readonly int $actual)
    {
        parent::__construct("The {$entity} version is {$actual}, not {$expected}.");
    }
}

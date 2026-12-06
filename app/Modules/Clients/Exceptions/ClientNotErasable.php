<?php

namespace App\Modules\Clients\Exceptions;

use RuntimeException;

/**
 * Клієнта склеєно з іншим: стирати треба живого клієнта, у якого його склеєно (client:erase стирає й усіх склеєних
 * із ним), інакше записи, перенесені склейкою, лишилися б з ПД.
 */
final class ClientNotErasable extends RuntimeException
{
    public function __construct(public readonly string $mergedIntoId)
    {
        parent::__construct("The client is merged into [{$mergedIntoId}]: erase that client instead.");
    }
}

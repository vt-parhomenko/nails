<?php

namespace App\Modules\Catalog\Exceptions;

use RuntimeException;

/**
 * Послугу не можна видалити: вона входить до живих комбо (арх. 4.3). Спершу її прибирають зі складу комбо.
 * HTTP-шар — 409 service_in_use.
 */
final class ServiceUsedInCombos extends RuntimeException
{
    /**
     * @param  array<string, string>  $combos  id комбо => назва
     */
    public function __construct(public readonly array $combos)
    {
        parent::__construct('The service is an item of '.count($combos).' combo(s).');
    }
}

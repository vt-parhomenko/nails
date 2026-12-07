<?php

namespace App\Modules\Clients\Exceptions;

use RuntimeException;

/**
 * Номер уже має інший живий клієнт тенанта (частковий unique clients_phone_unique, арх. 4.5): двох живих клієнтів
 * з одним номером не буває — їх треба склеїти. HTTP-шар — 422 з полем phone.
 */
final class ClientPhoneTaken extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Another live client of the tenant already has this phone.');
    }
}

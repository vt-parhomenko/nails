<?php

namespace App\Modules\Clients\Data;

/**
 * Підсумок client:erase (арх. 15.2): стерті клієнти (сам клієнт і склеєні з ним) і скільки записів знеособлено.
 */
final readonly class ErasedClient
{
    /**
     * @param  list<string>  $clientIds
     */
    public function __construct(
        public array $clientIds,
        public int $appointments,
    ) {}
}

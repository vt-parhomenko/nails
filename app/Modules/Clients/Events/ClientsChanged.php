<?php

namespace App\Modules\Clients\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Клієнти тенанта змінилися (арх. 3.2): створення, зміна імені чи телефону, чорний список, склейка й роз'єднання,
 * стирання. Після коміту; з AI-віхи — скидання словника STT (імена, арх. 8.3). Лічильники візитів події не дають.
 */
final readonly class ClientsChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $clientIds
     */
    public function __construct(
        public string $tenantId,
        public array $clientIds,
    ) {}
}

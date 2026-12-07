<?php

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Events\ClientsChanged;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Що робить кожна зміна клієнтів наприкінці транзакції (арх. 3.2): подія ClientsChanged після коміту (з AI-віхи —
 * скидання словника STT за іменами). На вікна клієнти не впливають, тож calendar_version не росте (крім стирання,
 * яке змінює імена в записах).
 */
final readonly class ClientSideEffects
{
    public function __construct(private Dispatcher $events) {}

    /**
     * @param  list<string>  $clientIds
     */
    public function changed(string $tenantId, array $clientIds): void
    {
        $this->events->dispatch(new ClientsChanged($tenantId, array_values(array_unique($clientIds))));
    }
}

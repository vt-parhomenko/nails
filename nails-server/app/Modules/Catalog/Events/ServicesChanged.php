<?php

namespace App\Modules\Catalog\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Послуги тенанта змінилися (арх. 3.2): створення, зміна, видалення, склад комбо, додаткові, розмовні назви,
 * перевизначення для майстра. Після коміту: purge сторінок із послугами (Tenants\Listeners\PurgeTenantPages);
 * з AI-віхи — скидання словника STT (послуги й аліаси). calendar_version++ робить сама Action у своїй транзакції.
 */
final readonly class ServicesChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $serviceIds  змінені послуги
     */
    public function __construct(
        public string $tenantId,
        public string $slug,
        public array $serviceIds,
    ) {}
}

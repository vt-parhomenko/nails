<?php

namespace App\Modules\Tenants\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Персонал тенанта змінився (PATCH /staff/{id}, tenant:staff:add; арх. 3.2): ім'я, порядок, онлайн-запис,
 * активність. Після коміту — purge сторінок з майстрами (лендінг, запис, вхід Mini App). calendar_version++ (склад
 * кандидатів «будь-якого майстра» й вікна) робить сама Action у своїй транзакції.
 */
final readonly class StaffChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $staffIds
     */
    public function __construct(
        public string $tenantId,
        public string $slug,
        public array $staffIds,
    ) {}
}

<?php

namespace App\Modules\Scheduling\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Правила запису тенанта змінилися (арх. 3.2, задача 1.2.3): загальні правила або період. Після коміту — purge
 * сторінок, у bootstrap яких є правила (Tenants\Listeners\PurgeTenantPages: /{slug}/book, /{slug}/tg).
 * calendar_version++ робить сама Action у своїй транзакції (арх. 6.5).
 */
final readonly class BookingRulesChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $slug,
    ) {}
}

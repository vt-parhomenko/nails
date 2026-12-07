<?php

namespace App\Modules\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Денний ліміт AI тенанта вичерпано на добу $day за Києвом (арх. 8.9): один push майстру й повідомлення власнику
 * системи за добу. Ліміт оновлюється о 00:00.
 */
final readonly class DailyAiLimitReached implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $day,
    ) {}
}

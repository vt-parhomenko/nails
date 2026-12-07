<?php

namespace App\Modules\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Тенант використав $usedPercent (80, 95 чи 100 %) кредитів періоду (арх. 8.9): повідомлення власнику системи. Кожен
 * поріг — один раз за період.
 */
final readonly class CreditUsageThresholdReached implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $period,
        public int $usedPercent,
    ) {}
}

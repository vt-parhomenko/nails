<?php

namespace App\Modules\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Залишок кредитів періоду опустився до порогу $remainingPercent (20 % чи 5 %, арх. 8.9): push credits.low майстру
 * (у студії — власниці). Кожен поріг — один раз за період. Порогу 0 % відповідає CreditsExhausted.
 */
final readonly class CreditsLow implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $period,
        public int $remainingPercent,
    ) {}
}

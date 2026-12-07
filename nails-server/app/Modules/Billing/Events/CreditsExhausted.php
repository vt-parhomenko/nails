<?php

namespace App\Modules\Billing\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Кредити періоду вичерпано (арх. 8.9): платні операції (AI, SMS) зупинено, ручний інтерфейс, веб-запис і Telegram
 * працюють. Push credits.low майстру — один раз за період.
 */
final readonly class CreditsExhausted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $period,
    ) {}
}

<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\CreditState;

/**
 * Що бачить майстер (GET /api/v1/usage, арх. 8.9): лише відсоток залишку кредитів, стан, кінець періоду й чи вичерпано
 * денний ліміт AI. Жодних сум.
 */
final readonly class UsageSummary
{
    public function __construct(
        public int $remainingPercent,
        public CreditState $state,
        public string $periodEndsOn,
        public bool $aiDailyLimitReached,
    ) {}
}

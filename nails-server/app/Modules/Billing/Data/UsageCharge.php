<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use InvalidArgumentException;

/**
 * Оцінка платного виклику перед ним (арх. 8.9, крок 1): найгірший випадок собівартості в мікродоларах — вхідні токени ×
 * ціна входу + max_tokens × ціна виходу, тривалість аудіо × ціна STT або сегменти × тариф SMS
 * (Billing\Contracts\CostEstimator). Резерв не зберігається.
 */
final readonly class UsageCharge
{
    public function __construct(
        public UsageKind $kind,
        public UsagePurpose $purpose,
        public int $estimatedMicros,
    ) {
        if ($estimatedMicros < 0) {
            throw new InvalidArgumentException('An estimate cannot be negative.');
        }
    }
}

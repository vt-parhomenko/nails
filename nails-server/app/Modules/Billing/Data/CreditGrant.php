<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Support\CreditMath;

/**
 * Результат разового поповнення (credits:grant): скільки нараховано й баланс періоду після нього (кредити).
 */
final readonly class CreditGrant
{
    public function __construct(
        public string $period,
        public int $credits,
        public int $granted,
        public int $spent,
    ) {}

    public function remainingPercent(): int
    {
        return CreditMath::remainingPercent($this->granted, $this->spent);
    }
}

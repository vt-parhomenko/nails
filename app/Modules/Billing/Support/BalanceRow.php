<?php

namespace App\Modules\Billing\Support;

/**
 * Рядок credit_balances під блокуванням (FOR UPDATE): період, нараховано й витрачено (кредити), пороги вже надісланих
 * сповіщень.
 */
final readonly class BalanceRow
{
    public function __construct(
        public string $period,
        public int $granted,
        public int $spent,
        public ?int $staffAlertPercent,
        public ?int $ownerAlertPercent,
    ) {}

    public function remaining(): int
    {
        return $this->granted - $this->spent;
    }
}

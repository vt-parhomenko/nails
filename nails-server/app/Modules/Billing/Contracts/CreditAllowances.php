<?php

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Data\CreditAllowance;

/**
 * Чинний ліміт тенанта (credit_allowances) для консолі оператора й інших модулів. Викликається в транзакції тенанта.
 */
interface CreditAllowances
{
    public function current(string $tenantId): ?CreditAllowance;
}

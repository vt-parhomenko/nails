<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Support\AllowanceRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Типовий ліміт (config billing.defaults, Z16) тенанту, у якого ліміту ще немає: tenant:create і demo:seed (арх. 14.7).
 * Наявний ліміт не змінює.
 */
final readonly class SetDefaultCreditAllowance
{
    public function __construct(private SetCreditAllowance $set) {}

    /**
     * @return bool чи створено ліміт
     */
    public function handle(Connection $db, string $tenantId, string $setBy, CarbonImmutable $now): bool
    {
        if (AllowanceRows::exists($db, $tenantId)) {
            return false;
        }

        $this->set->handle($db, $tenantId, AllowanceSettings::defaults(), $setBy, 'default allowance', $now);

        return true;
    }
}

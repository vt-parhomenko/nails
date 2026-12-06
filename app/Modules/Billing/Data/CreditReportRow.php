<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Support\CreditMath;

/**
 * Рядок звіту оператора (credits:report, арх. 14.7): суми в кредитах і собівартість у мікродоларах за період.
 */
final readonly class CreditReportRow
{
    /**
     * @param  array<string, int>  $costByKind  UsageKind value => мікродолари собівартості
     */
    public function __construct(
        public string $tenantId,
        public string $slug,
        public string $period,
        public int $granted,
        public int $spent,
        public array $costByKind,
        public int $events,
    ) {}

    public function remaining(): int
    {
        return $this->granted - $this->spent;
    }

    /** Використано від нарахованого, %. */
    public function usedPercent(): int
    {
        return CreditMath::sharePercent($this->spent, $this->granted);
    }
}

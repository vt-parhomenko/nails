<?php

namespace App\Modules\Billing\Data;

/**
 * Звіт про витрати майстру (reports:usage-staff, арх. 9.5): залишок і частки AI, SMS та інших платних послуг у
 * відсотках від обсягу періоду — без сум у гривнях чи доларах. Частки рахуються від нарахованого за період, тож
 * залишок + частки ≈ 100 % (з точністю до округлення; перевитрата показується як залишок 0 %).
 */
final readonly class UsageShares
{
    public function __construct(
        public string $period,
        public int $remainingPercent,
        public int $usedPercent,
        public int $aiPercent,
        public int $smsPercent,
        public int $otherPercent,
    ) {}
}

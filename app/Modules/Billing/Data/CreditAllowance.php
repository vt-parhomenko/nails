<?php

namespace App\Modules\Billing\Data;

use Carbon\CarbonImmutable;

/**
 * Чинний ліміт тенанта: останній рядок credit_allowances з effective_from не пізніше моменту.
 */
final readonly class CreditAllowance
{
    public function __construct(
        public string $id,
        public CarbonImmutable $effectiveFrom,
        public AllowanceSettings $settings,
        public string $setBy,
        public ?string $note,
    ) {}
}

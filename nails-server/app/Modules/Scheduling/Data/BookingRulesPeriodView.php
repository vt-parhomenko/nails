<?php

namespace App\Modules\Scheduling\Data;

/**
 * Період з іншими правилами запису (GET/POST/PATCH /booking-rules/periods, арх. 4.4, 7.4). У values null —
 * «як у загальних правилах».
 */
final readonly class BookingRulesPeriodView
{
    /**
     * @param  array<string, int|bool|string|null>  $values  поля BookingRuleFields::PERIOD
     */
    public function __construct(
        public string $id,
        public string $dateFrom,
        public ?string $dateTo,
        public array $values,
        public int $version,
    ) {}
}

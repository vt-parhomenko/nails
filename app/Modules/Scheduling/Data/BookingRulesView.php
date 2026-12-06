<?php

namespace App\Modules\Scheduling\Data;

/**
 * Загальні правила запису — дефолтний рядок booking_rules (GET/PUT /booking-rules, арх. 4.4, 7.4).
 */
final readonly class BookingRulesView
{
    /**
     * @param  array<string, int|bool|string|null>  $values  усі поля BookingRuleFields::all(); null лише в slot_step_minutes
     */
    public function __construct(
        public string $id,
        public array $values,
        public int $version,
    ) {}
}

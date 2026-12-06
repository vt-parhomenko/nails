<?php

namespace App\Modules\Booking\Data;

use Carbon\CarbonImmutable;

/**
 * Вільне вікно, яке пропонуємо замість зайнятого (409 slot_taken, арх. 6.5, крок 6).
 */
final readonly class SlotOption
{
    public function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public string $staffId,
    ) {}
}

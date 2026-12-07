<?php

namespace App\Modules\Ai\Data;

/**
 * Ключ OpenRouter з Management API чи GET /key (арх. 8.2): накопичена витрата в мікродоларах, ліміт і його скидання.
 * Суми — з JSON-чисел OpenRouter у доларах, переведені в цілі мікродолари без float-арифметики.
 */
final readonly class KeyUsage
{
    public function __construct(
        public ?string $hash,
        public ?string $label,
        public int $usageMicros,
        public int $usageDailyMicros,
        public ?int $limitMicros,
        public ?string $limitReset,
        public bool $disabled,
    ) {}
}

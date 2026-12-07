<?php

namespace App\Modules\Clients\Data;

/**
 * Підсумок names:seed: скільки пар (канон, форма) додано й видалено та скільки їх тепер у довіднику.
 */
final readonly class NameVariantsSeedResult
{
    public function __construct(
        public int $inserted,
        public int $deleted,
        public int $total,
    ) {}

    public function changed(): bool
    {
        return $this->inserted > 0 || $this->deleted > 0;
    }
}

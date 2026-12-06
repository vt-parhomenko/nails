<?php

namespace App\Modules\Catalog\Data;

/**
 * Основна послуга тенанта (арх. 4.3): з довідника (catalogCode) або кастомна (null). Ціна — у копійках.
 * Буфери null — з правил запису.
 */
final readonly class NewService
{
    public function __construct(
        public string $name,
        public int $durationMin,
        public int $priceAmount,
        public ?string $catalogCode = null,
        public ?int $bufferBeforeMin = null,
        public ?int $bufferAfterMin = null,
        public int $position = 0,
    ) {}
}

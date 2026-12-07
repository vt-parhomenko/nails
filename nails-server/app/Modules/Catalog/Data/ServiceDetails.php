<?php

namespace App\Modules\Catalog\Data;

use App\Modules\Catalog\Enums\ServiceKind;

/**
 * Послуга тенанта для інших модулів (алгоритм слотів, запис). Ціна — у копійках; буфери null — з правил запису.
 */
final readonly class ServiceDetails
{
    public function __construct(
        public string $id,
        public ServiceKind $kind,
        public string $name,
        public int $durationMin,
        public int $priceAmount,
        public ?int $bufferBeforeMin,
        public ?int $bufferAfterMin,
        public bool $isActive,
        public bool $isBookableOnline,
        /** Ціна «від»: остаточна залежить від роботи (сторінка запису показує «від 500 ₴»). */
        public bool $priceIsFrom = false,
    ) {}

    /**
     * Чи може клієнт записатися на послугу сам (сторінка запису, Mini App, клієнтський агент; арх. 6.7): активна,
     * не додаткова й дозволена для онлайн-запису.
     */
    public function canBeBookedByClients(): bool
    {
        return $this->isActive && $this->kind !== ServiceKind::Addon && $this->isBookableOnline;
    }
}

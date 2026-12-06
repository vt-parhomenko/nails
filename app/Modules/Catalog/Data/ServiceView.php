<?php

namespace App\Modules\Catalog\Data;

use App\Modules\Catalog\Enums\ServiceKind;

/**
 * Послуга тенанта, як її бачить API майстра (GET /services, арх. 7.4): однаково для послуги з довідника
 * (catalogServiceId) і кастомної (null). Ціна — у копійках; буфери null — з правил запису.
 */
final readonly class ServiceView
{
    /**
     * @param  list<string>  $comboItemIds  складові комбо за порядком (для інших типів — порожньо)
     * @param  list<string>  $addonIds  додаткові послуги за порядком
     * @param  list<string>  $aliases  розмовні назви, нормалізовані, за абеткою
     */
    public function __construct(
        public string $id,
        public ServiceKind $kind,
        public string $name,
        public ?string $description,
        public ?string $catalogServiceId,
        public ?string $catalogCategoryId,
        public int $durationMin,
        public int $priceAmount,
        public bool $priceIsFrom,
        public ?int $bufferBeforeMin,
        public ?int $bufferAfterMin,
        public bool $isBookableOnline,
        public bool $isActive,
        public int $position,
        public array $comboItemIds,
        public array $addonIds,
        public array $aliases,
        public int $version,
    ) {}
}

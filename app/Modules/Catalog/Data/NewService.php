<?php

namespace App\Modules\Catalog\Data;

use App\Modules\Catalog\Enums\ServiceKind;

/**
 * Нова послуга тенанта (арх. 4.3, 4.3.1) — вхід Actions\CreateService.
 *
 * - З довідника: catalogServiceId (API) або catalogCode (demo:seed); категорію сервер бере з позиції довідника.
 *   Кастомна — обидва null, категорія categoryId необов'язкова (null — група «Інше»).
 * - kind null — тип-підказка позиції довідника (default_kind), для кастомної — main.
 * - Назву, ціну (копійки) й тривалість задає майстер в обох випадках. Буфери null — з правил запису.
 * - position null — у кінець списку.
 * - comboItemIds — складові комбо (лише для combo), addonIds — додаткові до main/combo, aliases — розмовні назви.
 */
final readonly class NewService
{
    /**
     * @param  list<string>  $comboItemIds
     * @param  list<string>  $addonIds
     * @param  list<string>  $aliases
     */
    public function __construct(
        public string $name,
        public int $durationMin,
        public int $priceAmount,
        public ?ServiceKind $kind = null,
        public ?string $catalogServiceId = null,
        public ?string $catalogCode = null,
        public ?string $categoryId = null,
        public ?string $description = null,
        public bool $priceIsFrom = false,
        public ?int $bufferBeforeMin = null,
        public ?int $bufferAfterMin = null,
        public bool $isBookableOnline = true,
        public bool $isActive = true,
        public ?int $position = null,
        public array $comboItemIds = [],
        public array $addonIds = [],
        public array $aliases = [],
    ) {}
}

<?php

namespace App\Modules\Catalog\Data;

/**
 * Підсумок catalog:seed: скільки позицій додано, змінено й деактивовано.
 */
final readonly class CatalogSeedResult
{
    public function __construct(
        public int $categoriesInserted,
        public int $categoriesUpdated,
        public int $categoriesDeactivated,
        public int $servicesInserted,
        public int $servicesUpdated,
        public int $servicesDeactivated,
    ) {}

    public function changed(): bool
    {
        return $this->categoriesInserted + $this->categoriesUpdated + $this->categoriesDeactivated
            + $this->servicesInserted + $this->servicesUpdated + $this->servicesDeactivated > 0;
    }
}

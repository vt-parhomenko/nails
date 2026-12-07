<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Catalog\Data\ServiceDetails;

/**
 * Перевірений вибір послуг на рівні тенанта (без перевизначень майстрів): основна послуга чи комбо, додаткові до
 * неї в порядку service_addons і складові комбо. Внутрішній тип SelectionCatalog.
 */
final readonly class Selection
{
    /**
     * @param  list<ServiceDetails>  $addons
     * @param  list<string>  $comboItemIds
     */
    public function __construct(
        public ServiceDetails $main,
        public array $addons,
        public array $comboItemIds,
    ) {}
}

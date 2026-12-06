<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Tenants\Data\StaffMember;

/**
 * Перевірений вибір для вікон і запису (арх. 6.1, 6.4): основна послуга чи комбо, додаткові до неї й майстер —
 * конкретний або «будь-який» (staff = null).
 */
final readonly class BookingTarget
{
    /**
     * @param  list<ServiceDetails>  $addons  у порядку service_addons
     * @param  array<string, list<ServiceDetails>>  $performers  хто виконує весь вибір (для конкретного майстра — лише
     *                                                           він) → послуги так, як їх виконує цей майстер
     */
    public function __construct(
        public ServiceDetails $service,
        public array $addons,
        public ?StaffMember $staff,
        public array $performers = [],
    ) {}

    public function isAnyStaff(): bool
    {
        return $this->staff === null;
    }

    /**
     * Найменші тривалість і ціна вибору серед майстрів та чи різняться ціни (картка «від … ₴», арх. 6.4).
     *
     * @return array{int, int, bool} [хв, копійки, ціни різні]
     */
    public function cheapest(): array
    {
        $durations = [];
        $prices = [];

        foreach ($this->performers as $services) {
            $durations[] = array_sum(array_map(static fn (ServiceDetails $s): int => $s->durationMin, $services));
            $prices[] = array_sum(array_map(static fn (ServiceDetails $s): int => $s->priceAmount, $services));
        }

        if ($durations === []) {
            $all = [$this->service, ...$this->addons];

            return [
                array_sum(array_map(static fn (ServiceDetails $s): int => $s->durationMin, $all)),
                array_sum(array_map(static fn (ServiceDetails $s): int => $s->priceAmount, $all)),
                false,
            ];
        }

        return [min($durations), min($prices), count(array_unique($prices)) > 1];
    }

    /**
     * @return list<string>
     */
    public function addonIds(): array
    {
        return array_map(static fn (ServiceDetails $addon): string => $addon->id, $this->addons);
    }
}

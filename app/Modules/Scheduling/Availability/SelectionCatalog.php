<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\SelectionField;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use Illuminate\Container\Attributes\Scoped;

/**
 * Послуги вибору (арх. 6.1) для рушія вікон і перевірки запиту (BookingTargets): основна послуга чи комбо, додаткові
 * до неї, складові комбо — і хто з майстрів виконує весь вибір. Працює в транзакції тенанта через ServiceDirectory.
 */
#[Scoped]
final readonly class SelectionCatalog
{
    public function __construct(private ServiceDirectory $services) {}

    /**
     * @param  list<string>  $addonIds
     *
     * @throws InvalidSelection
     */
    public function load(Audience $audience, string $serviceId, array $addonIds): Selection
    {
        $isClient = $audience === Audience::Client;
        $main = $this->services->find($serviceId);

        if ($main === null || ! $main->isActive || $main->kind === ServiceKind::Addon || ($isClient && ! $main->isBookableOnline)) {
            throw new InvalidSelection(SelectionField::Service, __($isClient ? 'booking.service_unavailable' : 'booking.service_inactive'));
        }

        $allowed = $addonIds === [] ? [] : $this->services->addonIdsFor($main->id);
        $requested = array_values(array_unique($addonIds));
        $addons = [];

        // Порядок додаткових — як у service_addons, а не як у запиті: позиції запису й ціна не залежать від клієнта.
        foreach ($allowed as $addonId) {
            if (! in_array($addonId, $requested, true)) {
                continue;
            }

            $addon = $this->services->find($addonId);

            if ($addon === null || $addon->kind !== ServiceKind::Addon || ! $addon->isActive || ($isClient && ! $addon->isBookableOnline)) {
                throw new InvalidSelection(SelectionField::Addons, __('booking.addon_unavailable'));
            }

            $addons[] = $addon;
        }

        if (count($addons) !== count($requested)) {
            throw new InvalidSelection(SelectionField::Addons, __('booking.addon_unavailable'));
        }

        $comboItems = $main->kind === ServiceKind::Combo ? $this->services->comboItemIds($main->id) : [];

        return new Selection($main, $addons, $comboItems);
    }

    /**
     * Хто з майстрів виконує весь вибір: основну послугу чи комбо (для комбо — і кожну складову) і кожну додаткову.
     * Порядок — як у $staffIds.
     *
     * @param  list<string>  $staffIds
     * @return array<string, list<ServiceDetails>> майстер → послуги вибору так, як їх виконує він (основна першою)
     */
    public function performedBy(Selection $selection, array $staffIds): array
    {
        $chosen = [$selection->main, ...$selection->addons];
        $ids = array_values(array_unique([...array_map(static fn (ServiceDetails $s): string => $s->id, $chosen), ...$selection->comboItemIds]));
        $byStaff = $this->services->forStaffMembers($ids, $staffIds);
        $result = [];

        foreach ($staffIds as $staffId) {
            $own = $byStaff[$staffId] ?? [];

            foreach ($selection->comboItemIds as $itemId) {
                if (! isset($own[$itemId])) {
                    continue 2;
                }
            }

            $services = [];

            foreach ($chosen as $service) {
                if (! isset($own[$service->id])) {
                    continue 2;
                }

                $services[] = $own[$service->id];
            }

            $result[$staffId] = $services;
        }

        return $result;
    }
}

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

            if (! self::performsComboItems($own, $selection->comboItemIds)) {
                continue;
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

    /**
     * Які з основних послуг і комбо $mains виконує кожен майстер — за тим самим правилом, що й performedBy() для вибору
     * без додаткових (комбо — лише з усіма складовими), так, як їх виконує він (staff_services), у порядку $mains.
     * Трьома запитами на всіх майстрів (еталонна послуга сітки слотів дня, задача 1.4.13).
     *
     * @param  list<ServiceDetails>  $mains
     * @param  list<string>  $staffIds
     * @return array<string, list<ServiceDetails>> майстер → послуги, які він виконує (кожен майстер є в ключах)
     */
    public function performedMains(array $mains, array $staffIds): array
    {
        $comboIds = array_values(array_map(
            static fn (ServiceDetails $s): string => $s->id,
            array_filter($mains, static fn (ServiceDetails $s): bool => $s->kind === ServiceKind::Combo),
        ));
        $comboItems = $comboIds === [] ? [] : $this->services->comboItemIdsForMany($comboIds);
        $ids = array_values(array_unique([...array_map(static fn (ServiceDetails $s): string => $s->id, $mains), ...array_merge([], ...array_values($comboItems))]));
        $byStaff = $this->services->forStaffMembers($ids, $staffIds);
        $result = [];

        foreach ($staffIds as $staffId) {
            $own = $byStaff[$staffId] ?? [];
            $result[$staffId] = [];

            foreach ($mains as $main) {
                if (isset($own[$main->id]) && self::performsComboItems($own, $comboItems[$main->id] ?? [])) {
                    $result[$staffId][] = $own[$main->id];
                }
            }
        }

        return $result;
    }

    /**
     * Комбо майстер виконує лише тоді, коли виконує кожну його складову (арх. 6.8).
     *
     * @param  array<string, ServiceDetails>  $own  послуги, які виконує майстер (ServiceDirectory::forStaffMembers())
     * @param  list<string>  $comboItemIds
     */
    private static function performsComboItems(array $own, array $comboItemIds): bool
    {
        foreach ($comboItemIds as $itemId) {
            if (! isset($own[$itemId])) {
                return false;
            }
        }

        return true;
    }
}

<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Data\ServiceSpokenNames;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Models\CatalogService;
use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceAddon;
use App\Modules\Catalog\Models\ServiceAlias;
use App\Modules\Catalog\Models\ServiceComboItem;
use App\Modules\Catalog\Models\StaffService;

final class EloquentServiceDirectory implements ServiceDirectory
{
    public function find(string $serviceId): ?ServiceDetails
    {
        $service = Service::query()->find($serviceId);

        return $service === null ? null : self::details($service);
    }

    public function forStaff(string $serviceId, string $staffId): ?ServiceDetails
    {
        return $this->forStaffMembers([$serviceId], [$staffId])[$staffId][$serviceId] ?? null;
    }

    public function forStaffMembers(array $serviceIds, array $staffIds): array
    {
        if ($serviceIds === [] || $staffIds === []) {
            return [];
        }

        $services = Service::query()->whereIn('id', $serviceIds)->get()->keyBy('id');
        $overrides = StaffService::query()
            ->whereIn('staff_id', $staffIds)
            ->whereIn('service_id', $services->keys()->all())
            ->get()
            ->groupBy('staff_id');

        $result = [];

        foreach ($staffIds as $staffId) {
            $own = $overrides->get($staffId)?->keyBy('service_id');
            $result[$staffId] = [];

            foreach ($services as $id => $service) {
                /** @var StaffService|null $override */
                $override = $own?->get($id);

                // Рядок staff_services зберігає лише відмінність від типового: is_enabled = false — не виконує.
                if ($override === null || $override->is_enabled) {
                    $result[$staffId][(string) $id] = self::details($service, $override);
                }
            }
        }

        return $result;
    }

    public function addonIdsFor(string $serviceId): array
    {
        return $this->addonIdsForMany([$serviceId])[$serviceId] ?? [];
    }

    public function addonIdsForMany(array $serviceIds): array
    {
        $result = array_fill_keys($serviceIds, []);

        if ($serviceIds === []) {
            return $result;
        }

        $rows = ServiceAddon::query()
            ->whereIn('service_id', $serviceIds)
            ->orderBy('position')
            ->orderBy('addon_service_id')
            ->get(['service_id', 'addon_service_id']);

        foreach ($rows as $row) {
            $result[(string) $row->service_id][] = (string) $row->addon_service_id;
        }

        return $result;
    }

    public function comboItemIds(string $comboServiceId): array
    {
        return $this->comboItemIdsForMany([$comboServiceId])[$comboServiceId] ?? [];
    }

    public function comboItemIdsForMany(array $comboServiceIds): array
    {
        $result = array_fill_keys($comboServiceIds, []);

        if ($comboServiceIds === []) {
            return $result;
        }

        $rows = ServiceComboItem::query()
            ->whereIn('combo_service_id', $comboServiceIds)
            ->orderBy('position')
            ->orderBy('item_service_id')
            ->get(['combo_service_id', 'item_service_id']);

        foreach ($rows as $row) {
            $result[(string) $row->combo_service_id][] = (string) $row->item_service_id;
        }

        return $result;
    }

    public function addonsBookableByClients(): array
    {
        return array_values(Service::query()
            ->where('is_active', true)
            ->where('is_bookable_online', true)
            ->where('kind', ServiceKind::Addon->value)
            ->orderBy('position')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Service $service): ServiceDetails => self::details($service))
            ->all());
    }

    public function bookableByClients(): array
    {
        return array_values(array_filter($this->mainServices(), static fn (ServiceDetails $service): bool => $service->canBeBookedByClients()));
    }

    public function mainServices(): array
    {
        return array_values(Service::query()
            ->where('is_active', true)
            ->where('kind', '!=', ServiceKind::Addon->value)
            ->orderBy('position')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Service $service): ServiceDetails => self::details($service))
            ->all());
    }

    public function activeServices(): array
    {
        return array_values(Service::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Service $service): ServiceDetails => self::details($service))
            ->all());
    }

    public function spokenNames(): array
    {
        $services = Service::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'catalog_service_id']);

        if ($services->isEmpty()) {
            return [];
        }

        $aliases = ServiceAlias::query()
            ->whereIn('service_id', $services->pluck('id')->all())
            ->orderBy('alias_normalized')
            ->get(['service_id', 'alias_normalized'])
            ->groupBy('service_id');
        $synonyms = CatalogService::query()
            ->whereIn('id', $services->pluck('catalog_service_id')->filter()->unique()->values()->all())
            ->get(['id', 'synonyms'])
            ->keyBy('id');

        $result = [];

        foreach ($services as $service) {
            $result[] = new ServiceSpokenNames(
                serviceId: $service->id,
                name: $service->name,
                aliases: array_map(fn (ServiceAlias $alias): string => $alias->alias_normalized, array_values($aliases->get($service->id)?->all() ?? [])),
                synonyms: $service->catalog_service_id === null ? [] : ($synonyms->get($service->catalog_service_id)->synonyms ?? []),
            );
        }

        return $result;
    }

    private static function details(Service $service, ?StaffService $override = null): ServiceDetails
    {
        return new ServiceDetails(
            id: $service->id,
            kind: $service->kind,
            name: $service->name,
            durationMin: $override->duration_min ?? $service->duration_min,
            priceAmount: $override->price_amount ?? $service->price_amount,
            bufferBeforeMin: $service->buffer_before_min,
            bufferAfterMin: $service->buffer_after_min,
            isActive: $service->is_active,
            isBookableOnline: $service->is_bookable_online,
            priceIsFrom: $service->price_is_from,
        );
    }
}

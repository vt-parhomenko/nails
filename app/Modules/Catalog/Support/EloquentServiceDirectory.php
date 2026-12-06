<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceAddon;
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
        return array_values(ServiceAddon::query()
            ->where('service_id', $serviceId)
            ->orderBy('position')
            ->orderBy('addon_service_id')
            ->pluck('addon_service_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function comboItemIds(string $comboServiceId): array
    {
        return array_values(ServiceComboItem::query()
            ->where('combo_service_id', $comboServiceId)
            ->orderBy('position')
            ->orderBy('item_service_id')
            ->pluck('item_service_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function bookableByClients(): array
    {
        return array_values(Service::query()
            ->where('is_active', true)
            ->where('is_bookable_online', true)
            ->where('kind', '!=', ServiceKind::Addon->value)
            ->orderBy('position')
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (Service $service): ServiceDetails => self::details($service))
            ->all());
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

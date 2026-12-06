<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Models\Service;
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
        $service = Service::query()->find($serviceId);

        if ($service === null) {
            return null;
        }

        $override = StaffService::query()->where('staff_id', $staffId)->where('service_id', $service->id)->first();

        if ($override !== null && ! $override->is_enabled) {
            return null;
        }

        return self::details($service, $override);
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

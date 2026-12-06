<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Models\Service;

final class EloquentServiceDirectory implements ServiceDirectory
{
    public function find(string $serviceId): ?ServiceDetails
    {
        $service = Service::query()->find($serviceId);

        return $service === null ? null : self::details($service);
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

    private static function details(Service $service): ServiceDetails
    {
        return new ServiceDetails(
            id: $service->id,
            kind: $service->kind,
            name: $service->name,
            durationMin: $service->duration_min,
            priceAmount: $service->price_amount,
            bufferBeforeMin: $service->buffer_before_min,
            bufferAfterMin: $service->buffer_after_min,
            isActive: $service->is_active,
            isBookableOnline: $service->is_bookable_online,
            priceIsFrom: $service->price_is_from,
        );
    }
}

<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Models\Service;

final class EloquentServiceDirectory implements ServiceDirectory
{
    public function find(string $serviceId): ?ServiceDetails
    {
        $service = Service::query()->find($serviceId);

        if ($service === null) {
            return null;
        }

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
        );
    }
}

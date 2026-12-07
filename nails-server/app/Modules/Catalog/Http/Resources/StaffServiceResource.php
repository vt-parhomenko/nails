<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Data\StaffServiceOverride;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Налаштування послуги для майстра (GET/PUT /staff/{id}/services, арх. 4.3, 6.1).
 *
 * @property-read StaffServiceOverride $resource
 */
final class StaffServiceResource extends JsonResource
{
    public function __construct(private readonly StaffServiceOverride $setting)
    {
        parent::__construct($setting);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'service_id' => $this->setting->serviceId,
            /** Чи виконує майстер послугу (клієнти й агент пропонують його лише на неї). */
            'is_enabled' => $this->setting->isEnabled,
            /** Ціна майстра в копійках; `null` — як у послузі. */
            'price_amount' => $this->setting->priceAmount,
            /** Тривалість майстра в хвилинах; `null` — як у послузі. */
            'duration_min' => $this->setting->durationMin,
        ];
    }
}

<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\ClientDays;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/public/v1/{slug}/availability/days (арх. 7.5): дати з вільними вікнами для календаря.
 *
 * @property-read ClientDays $resource
 */
final class ClientDaysResource extends JsonResource
{
    public function __construct(private readonly ClientDays $days)
    {
        parent::__construct($days);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'service_id' => $this->days->serviceId,
            /** Обрані додаткові послуги (порядок — як у послузі). */
            'addon_ids' => $this->days->addonIds,
            /** Майстер; `null` — «будь-який вільний майстер». */
            'staff_id' => $this->days->staffId,
            /** Часовий пояс IANA тенанта, у якому задано дати. */
            'timezone' => $this->days->timezone,
            /** @format date */
            'from' => $this->days->from,
            /** @format date */
            'to' => $this->days->to,
            /**
             * Дати періоду, де є хоча б одне вікно (за зростанням). Решта днів календаря неактивні: вихідний, усе зайнято,
             * мінімальний час до запису або за горизонтом запису.
             */
            'days' => $this->days->dates,
        ];
    }
}

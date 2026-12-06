<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\ClientSlots;
use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/public/v1/{slug}/availability/slots (арх. 7.5). Моменти — ISO 8601 у зсуві часового поясу тенанта.
 *
 * @property-read ClientSlots $resource
 */
final class ClientSlotsResource extends JsonResource
{
    public function __construct(private readonly ClientSlots $slots)
    {
        parent::__construct($slots);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'service_id' => $this->slots->serviceId,
            /** Обрані додаткові послуги (порядок — як у послузі). */
            'addon_ids' => $this->slots->addonIds,
            /** Майстер; `null` — «будь-який вільний майстер». */
            'staff_id' => $this->slots->staffId,
            /** Часовий пояс IANA тенанта, у якому задано дату й зсуви моментів. */
            'timezone' => $this->slots->timezone,
            /** @format date */
            'date' => $this->slots->date,
            /** Тривалість запису (послуга чи комбо + додаткові), хв; для «будь-якого» — найменша серед майстрів. */
            'duration_min' => $this->slots->durationMin,
            /** Ціна в копійках; для «будь-якого» — найменша серед майстрів. */
            'price_amount' => $this->slots->priceAmount,
            /** Показувати «від …»: ціна послуги чи однієї з додаткових «від» або в майстрів різні ціни. */
            'price_is_from' => $this->slots->priceIsFrom,
            'currency' => $this->slots->currency,
            /**
             * Вікна за зростанням часу: уже після мінімального часу до запису й ущільнення. Кінець — за тривалістю
             * майстра, якого призначимо на це вікно.
             */
            'slots' => collect($this->slots->windows)->map(fn (TimeRange $window): array => [
                /** @format date-time */
                'start' => $this->moment($window->start),
                /** @format date-time */
                'end' => $this->moment($window->end),
            ])->values()->all(),
        ];
    }

    private function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->slots->timezone)->toIso8601String();
    }
}

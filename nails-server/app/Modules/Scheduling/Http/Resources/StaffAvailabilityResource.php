<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Data\Slot;
use App\Modules\Scheduling\Data\StaffAvailability;
use App\Modules\Scheduling\Data\StaffSlot;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/availability (арх. 7.4). Моменти — ISO 8601 у зсуві часового поясу тенанта.
 *
 * @property-read StaffAvailability $resource
 */
final class StaffAvailabilityResource extends JsonResource
{
    public function __construct(private readonly StaffAvailability $availability)
    {
        parent::__construct($availability);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'service_id' => $this->availability->serviceId,
            /** Обрані додаткові послуги (порядок — як у послузі). */
            'addon_ids' => $this->availability->addonIds,
            /** Майстер; `null` — «будь-який майстер». */
            'staff_id' => $this->availability->staffId,
            /** Часовий пояс IANA тенанта, у якому задано дати й зсуви моментів. */
            'timezone' => $this->availability->timezone,
            'currency' => $this->availability->currency,
            /** @format date */
            'from' => $this->availability->from,
            /** @format date */
            'to' => $this->availability->to,
            /** Майстри, які виконують вибір, з тривалістю (хв) і ціною (копійки) у кожного — за `position`. */
            'staff' => collect($this->availability->specs)->map(fn (ServiceSpec $spec, string $staffId): array => [
                'staff_id' => $staffId,
                'duration_min' => $spec->durationMin,
                'price_amount' => $spec->priceAmount,
            ])->values()->all(),
            /**
             * Кожна дата періоду. Вікна — уся сітка (мінімальний час, горизонт і ущільнення на майстра не діють);
             * `recommended` — вікно бачать і клієнти (ущільнення). `staff_ids` — хто може, у порядку призначення:
             * перший — найщільніший графік; `end` — за тривалістю першого.
             */
            'days' => collect($this->availability->days)->map(fn (DaySlots $day): array => [
                /** @format date */
                'date' => $day->date,
                'slots' => collect($day->slots)->map(fn (Slot $slot): array => [
                    /** @format date-time */
                    'start' => $this->moment($slot->start),
                    /** @format date-time */
                    'end' => $this->moment($day->endOf($slot)),
                    'recommended' => $slot->recommended(),
                    'staff_ids' => collect($slot->staff)->map(fn (StaffSlot $option): string => $option->staffId)->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    private function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->availability->timezone)->toIso8601String();
    }
}

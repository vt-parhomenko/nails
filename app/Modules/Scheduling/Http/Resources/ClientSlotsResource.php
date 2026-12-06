<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\ClientSlots;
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
        $duration = $this->slots->durationMin;

        return [
            'service_id' => $this->slots->serviceId,
            'staff_id' => $this->slots->staffId,
            /** Часовий пояс IANA тенанта, у якому задано дату й зсуви моментів. */
            'timezone' => $this->slots->timezone,
            /** @format date */
            'date' => $this->slots->date,
            /** Тривалість запису, хв. */
            'duration_min' => $duration,
            /** Ціна в копійках. */
            'price_amount' => $this->slots->priceAmount,
            'currency' => $this->slots->currency,
            /** Вікна за зростанням часу: уже після мінімального часу до запису (ущільнення — з задачі 1.2.4). */
            'slots' => array_map(fn (CarbonImmutable $start): array => [
                /** @format date-time */
                'start' => $this->moment($start),
                /** @format date-time */
                'end' => $this->moment($start->addMinutes($duration)),
            ], $this->slots->starts),
        ];
    }

    private function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->slots->timezone)->toIso8601String();
    }
}

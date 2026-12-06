<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\CalendarSlots;
use App\Modules\Scheduling\Data\GridSlot;
use App\Modules\Scheduling\Data\SlotGridDay;
use App\Modules\Scheduling\Data\StaffSlotGrid;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/calendar/slots (задача 1.4.13, арх. 7.24). Моменти — ISO 8601 у зсуві часового поясу тенанта.
 *
 * @property-read CalendarSlots $resource
 */
final class CalendarSlotsResource extends JsonResource
{
    public function __construct(private readonly CalendarSlots $grid)
    {
        parent::__construct($grid);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @format date */
            'from' => $this->grid->from,
            /** @format date */
            'to' => $this->grid->to,
            /** Часовий пояс IANA тенанта, у якому задано дати й зсуви моментів. */
            'timezone' => $this->grid->timezone,
            /** Версія календаря, на якій пораховано слоти (та сама, що в `GET /calendar`). */
            'calendar_version' => $this->grid->calendarVersion,
            /**
             * Момент, на який пораховано `past` і `min_lead` (початок наступної хвилини): пізніше слот, що починається
             * до цього моменту, застосунок може вважати минулим сам.
             *
             * @format date-time
             */
            'as_of' => $this->moment($this->grid->asOf),
            /** Послуга з запиту; `null` — у кожного майстра своя еталонна послуга (`staff[].service`). */
            'service_id' => $this->grid->serviceId,
            /** Додаткові з запиту (порядок — як у послузі). */
            'addon_ids' => $this->grid->addonIds,
            /** Майстри, яких бачить користувач, у порядку показу. */
            'staff' => collect($this->grid->staff)->map(fn (StaffSlotGrid $staff): array => [
                'staff_id' => $staff->staffId,
                /**
                 * Чи може клієнт зараз записатися онлайн до цього майстра на еталонну послугу: `enabled`;
                 * `booking_page_unavailable` — сторінка запису тенанта недоступна (немає правил запису чи тексту
                 * згоди); `staff_disabled` — онлайн-запис майстра вимкнено; `service_not_online` — послуга без
                 * онлайн-запису (чи майстер її не виконує). Не `enabled` — кожен майбутній слот `online_booking_off`.
                 */
                'online_booking' => $staff->onlineBooking->value,
                /**
                 * Еталонна послуга, для якої пораховано слоти: тривалість — як у цього майстра, разом з додатковими.
                 * `null` — майстер не виконує обраної послуги чи жодної активної: слотів немає.
                 */
                'service' => $staff->service === null ? null : [
                    'id' => $staff->service->id,
                    'name' => $staff->service->name,
                    'duration_min' => $staff->service->durationMin,
                ],
                /** Кожна дата періоду. */
                'days' => collect($staff->days)->map(fn (SlotGridDay $day): array => [
                    /** @format date */
                    'date' => $day->date,
                    /**
                     * Крок сітки, хв: `slot_step_minutes` правил дати або тривалість еталонної послуги з буферами
                     * (вікна впритул); `null` — немає еталонної послуги.
                     */
                    'slot_step_min' => $day->stepMinutes,
                    /**
                     * Вільні слоти за зростанням: моменти, з яких вміщується еталонна послуга, — як вікна сторінки
                     * запису (сітка починається заново від кінця кожного запису; вікна можуть перекриватися).
                     * Вільний час, де послуга не вміщується, слотів не має. Порожній список — вихідний чи все зайнято.
                     */
                    'slots' => collect($day->slots)->map(fn (GridSlot $slot): array => [
                        /** @format date-time */
                        'start' => $this->moment($slot->start),
                        /** @format date-time */
                        'end' => $this->moment($slot->end),
                        /** Сторінка запису пропонує цей час зараз. */
                        'offered' => $slot->offered,
                        /**
                         * Чому ні (перша за пріоритетом): `past`, `online_booking_off`, `beyond_horizon`, `min_lead`,
                         * `compaction`; `null` — пропонується.
                         */
                        'not_offered_reason' => $slot->notOfferedReason?->value,
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    private function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->grid->timezone)->toIso8601String();
    }
}

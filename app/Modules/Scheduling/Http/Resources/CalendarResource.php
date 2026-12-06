<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Booking\Data\CalendarAppointment;
use App\Modules\Scheduling\Data\Calendar;
use App\Modules\Scheduling\Data\CalendarDay;
use App\Modules\Scheduling\Data\StaffDay;
use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/calendar (арх. 7.4, 10.7). Моменти — ISO 8601 у зсуві часового поясу тенанта.
 *
 * @property-read Calendar $resource
 */
final class CalendarResource extends JsonResource
{
    public function __construct(private readonly Calendar $calendar)
    {
        parent::__construct($calendar);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @format date */
            'from' => $this->calendar->from,
            /** @format date */
            'to' => $this->calendar->to,
            /** Часовий пояс IANA тенанта, у якому задано дати й зсуви моментів. */
            'timezone' => $this->calendar->timezone,
            /** Зростає з кожною зміною розкладу, правил чи записів тенанта (арх. 6.5). */
            'calendar_version' => $this->calendar->calendarVersion,
            'days' => collect($this->calendar->days)->map(fn (CalendarDay $day): array => [
                /** @format date */
                'date' => $day->date,
                'staff' => collect($day->staff)->map(fn (StaffDay $staff): array => [
                    'staff_id' => $staff->staffId,
                    /** Ефективний робочий час (шаблон із винятками, без перерв); порожній список — вихідний. */
                    'work_intervals' => collect($staff->work)->map(fn (TimeRange $range): array => $this->range($range))->values()->all(),
                    /** Перерви в межах робочого часу. */
                    'breaks' => collect($staff->breaks)->map(fn (TimeRange $range): array => $this->range($range))->values()->all(),
                    /** Записи, що починаються цього дня, крім скасованих і відхилених. */
                    'appointments' => collect($staff->appointments)->map(fn (CalendarAppointment $a): array => [
                        'id' => $a->id,
                        'status' => $a->status,
                        /** @format date-time */
                        'starts_at' => $this->moment($a->startsAt),
                        /** @format date-time */
                        'ends_at' => $this->moment($a->endsAt),
                        'buffer_before_min' => $a->bufferBeforeMin,
                        'buffer_after_min' => $a->bufferAfterMin,
                        /** Ім'я клієнта, як його записав майстер, або ім'я з форми запису. */
                        'client_name' => $a->clientName,
                        /** Назви послуг запису за порядком. */
                        'service_names' => $a->serviceNames,
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * @return array{start: string, end: string}
     */
    private function range(TimeRange $range): array
    {
        return [
            /** @format date-time */
            'start' => $this->moment($range->start),
            /** @format date-time */
            'end' => $this->moment($range->end),
        ];
    }

    private function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->calendar->timezone)->toIso8601String();
    }
}

<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Booking\Data\CalendarAppointment;
use App\Platform\Support\TimeRange;

/**
 * День одного майстра в календарі (арх. 7.4, 10.7): ефективний робочий час, перерви в ньому й записи,
 * що починаються цього дня. Порожній work — вихідний.
 */
final readonly class StaffDay
{
    /**
     * @param  list<TimeRange>  $work
     * @param  list<TimeRange>  $breaks
     * @param  list<CalendarAppointment>  $appointments
     */
    public function __construct(
        public string $staffId,
        public array $work,
        public array $breaks,
        public array $appointments,
    ) {}
}

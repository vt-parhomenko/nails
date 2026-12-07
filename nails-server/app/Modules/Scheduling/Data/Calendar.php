<?php

namespace App\Modules\Scheduling\Data;

/**
 * Відповідь GET /api/v1/calendar (арх. 7.4, 10.7): розгорнуті дні періоду для майстрів, яких бачить користувач.
 */
final readonly class Calendar
{
    /**
     * @param  list<CalendarDay>  $days
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $timezone,
        public int $calendarVersion,
        public array $days,
    ) {}
}

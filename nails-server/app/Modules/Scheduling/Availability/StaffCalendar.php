<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\CalendarAppointment;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Data\Calendar;
use App\Modules\Scheduling\Data\CalendarDay;
use App\Modules\Scheduling\Data\StaffDay;
use App\Modules\Tenants\Data\TenantProfile;
use App\Platform\Support\LocalDateRange;
use App\Platform\Support\TimeRange;

/**
 * Розгорнутий календар v0 (GET /api/v1/calendar, арх. 7.4, 10.7, задача 1.1.8).
 *
 * Для кожної дати періоду й кожного майстра: ефективний робочий час і перерви — тижневий шаблон із винятками
 * розкладу (EffectiveSchedule, той самий, що й у AvailabilityEngine; винятки — задача 1.2.2) — і записи, що
 * починаються цього дня (крім скасованих і відхилених). Вільних вікон календар не рахує: для них є доступність
 * (аудиторія STAFF), правила запису на клієнті не дублюються.
 *
 * Працює в транзакції тенанта (middleware tenant.token). Для інших модулів — контракт StaffCalendars (агент майстра, 1.5.5).
 */
final class StaffCalendar implements StaffCalendars
{
    public function __construct(
        private readonly EffectiveSchedule $schedule,
        private readonly StaffAppointments $appointments,
    ) {}

    /**
     * @param  list<string>  $staffIds  майстри в порядку показу
     */
    public function build(TenantProfile $tenant, LocalDateRange $range, array $staffIds): Calendar
    {
        $timezone = $tenant->timezone;
        $dates = $range->dates();
        $plans = $this->schedule->dayPlans($staffIds, $dates, $timezone);
        $appointments = $this->appointmentsByStaffAndDate($staffIds, $range, $timezone);

        $days = [];

        foreach ($dates as $date) {
            $staffDays = [];

            foreach ($staffIds as $staffId) {
                $plan = $plans[$staffId][$date] ?? ['work' => [], 'breaks' => []];

                $staffDays[] = new StaffDay(
                    staffId: $staffId,
                    work: self::ranges($plan['work']),
                    breaks: self::ranges($plan['breaks']),
                    appointments: $appointments[$staffId][$date] ?? [],
                );
            }

            $days[] = new CalendarDay($date, $staffDays);
        }

        return new Calendar(
            from: $range->from->toDateString(),
            to: $range->to->toDateString(),
            timezone: $timezone,
            calendarVersion: $tenant->calendarVersion,
            days: $days,
        );
    }

    /**
     * @param  list<string>  $staffIds
     * @return array<string, array<string, list<CalendarAppointment>>> майстер → локальна дата початку → записи
     */
    private function appointmentsByStaffAndDate(array $staffIds, LocalDateRange $range, string $timezone): array
    {
        $grouped = [];

        foreach ($this->appointments->startingBetween($staffIds, $range->startsAt($timezone), $range->endsAt($timezone)) as $appointment) {
            $grouped[$appointment->staffId][$appointment->startsAt->setTimezone($timezone)->toDateString()][] = $appointment;
        }

        return $grouped;
    }

    /**
     * @param  list<array{int, int}>  $ranges
     * @return list<TimeRange>
     */
    private static function ranges(array $ranges): array
    {
        return array_map(static fn (array $r): TimeRange => TimeRange::fromTimestamps($r[0], $r[1]), $ranges);
    }
}

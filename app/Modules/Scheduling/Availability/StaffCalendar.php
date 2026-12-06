<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\CalendarAppointment;
use App\Modules\Scheduling\Data\Calendar;
use App\Modules\Scheduling\Data\CalendarDay;
use App\Modules\Scheduling\Data\StaffDay;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Modules\Scheduling\Models\ScheduleTemplate;
use App\Modules\Tenants\Data\TenantProfile;
use App\Platform\Support\LocalDateRange;
use App\Platform\Support\TimeRange;
use Illuminate\Support\Collection;

/**
 * Розгорнутий календар v0 (GET /api/v1/calendar, арх. 7.4, 10.7, задача 1.1.8).
 *
 * Для кожної дати періоду й кожного майстра: ефективний робочий час і перерви з тижневого шаблону (та сама
 * WorkIntervals, що й у AvailabilityEngine) і записи, що починаються цього дня (крім скасованих і відхилених).
 * Винятків розкладу ще немає (1.2.2), тож робочий час — лише з шаблону. Вільних вікон календар не рахує:
 * для них є доступність (аудиторія STAFF), правила запису на клієнті не дублюються.
 *
 * Працює в транзакції тенанта (middleware tenant.token).
 */
final class StaffCalendar
{
    public function __construct(
        private readonly WorkIntervals $workIntervals,
        private readonly StaffAppointments $appointments,
    ) {}

    /**
     * @param  list<string>  $staffIds  майстри в порядку показу
     */
    public function build(TenantProfile $tenant, LocalDateRange $range, array $staffIds): Calendar
    {
        $timezone = $tenant->timezone;
        $dates = $range->dates();
        $templates = $this->templates($staffIds, $range->from->toDateString(), $range->to->toDateString());
        $appointments = $this->appointmentsByStaffAndDate($staffIds, $range, $timezone);

        $days = [];

        foreach ($dates as $date) {
            $staffDays = [];

            foreach ($staffIds as $staffId) {
                $template = $templates->first(fn (ScheduleTemplate $t): bool => $t->staff_id === $staffId
                    && $t->valid_from->toDateString() <= $date
                    && ($t->valid_to === null || $date <= $t->valid_to->toDateString()));

                $plan = $template === null
                    ? ['work' => [], 'breaks' => []]
                    : $this->workIntervals->dayPlan($this->intervalsOf($template), $date, $timezone);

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
     * @return Collection<int, ScheduleTemplate>
     */
    private function templates(array $staffIds, string $from, string $to): Collection
    {
        if ($staffIds === []) {
            return new Collection;
        }

        return ScheduleTemplate::query()
            ->with('intervals')
            ->whereIn('staff_id', $staffIds)
            ->where('valid_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))
            ->orderBy('valid_from')
            ->get();
    }

    /**
     * @return list<array{weekday: int, start: string, end: string, kind: IntervalKind}>
     */
    private function intervalsOf(ScheduleTemplate $template): array
    {
        $intervals = [];

        foreach ($template->intervals as $interval) {
            $intervals[] = [
                'weekday' => $interval->weekday,
                'start' => $interval->start_time,
                'end' => $interval->end_time,
                'kind' => $interval->kind,
            ];
        }

        return $intervals;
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

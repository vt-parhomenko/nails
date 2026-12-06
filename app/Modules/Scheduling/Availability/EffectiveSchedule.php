<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Scheduling\Enums\IntervalKind;
use App\Modules\Scheduling\Models\ScheduleException;
use App\Modules\Scheduling\Models\ScheduleExceptionInterval;
use App\Modules\Scheduling\Models\ScheduleTemplate;
use App\Modules\Scheduling\Models\ScheduleTemplateInterval;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Ефективний розклад майстрів по днях (арх. 6.2, задача 1.2.2): версія тижневого шаблону, що діє на дату, і винятки
 * цієї дати в порядку створення — через WorkIntervals. Одне джерело для рушія вікон (AvailabilityEngine) і календаря
 * (StaffCalendar), тож майстер і клієнти бачать той самий робочий час.
 *
 * Працює в транзакції тенанта (RLS і TenantScope — лише поточний тенант). Шаблони й винятки читаються двома
 * запитами на весь діапазон.
 */
final readonly class EffectiveSchedule
{
    public function __construct(private WorkIntervals $workIntervals) {}

    /**
     * @param  list<string>  $staffIds
     * @param  list<string>  $dates  локальні дати тенанта Y-m-d за зростанням
     * @return array<string, array<string, array{work: list<array{int, int}>, breaks: list<array{int, int}>}>> майстер → дата → день
     */
    public function dayPlans(array $staffIds, array $dates, string $timezone): array
    {
        if ($staffIds === [] || $dates === []) {
            return [];
        }

        $from = $dates[0];
        $to = $dates[array_key_last($dates)];
        $templates = $this->templates($staffIds, $from, $to);
        $exceptions = $this->exceptions($staffIds, $from, $to);
        $result = [];

        foreach ($staffIds as $staffId) {
            foreach ($dates as $date) {
                $template = $templates->first(fn (ScheduleTemplate $t): bool => $t->staff_id === $staffId
                    && $t->valid_from->toDateString() <= $date
                    && ($t->valid_to === null || $date <= $t->valid_to->toDateString()));

                $dayExceptions = $exceptions
                    ->filter(fn (ScheduleException $e): bool => $e->staff_id === $staffId
                        && $e->date_from->toDateString() <= $date && $date <= $e->date_to->toDateString())
                    ->map(fn (ScheduleException $e): array => ['mode' => $e->mode, 'intervals' => self::intervalsOf($e->intervals)])
                    ->values()
                    ->all();

                $result[$staffId][$date] = $this->workIntervals->dayPlan(
                    $template === null ? [] : self::intervalsOf($template->intervals),
                    $date,
                    $timezone,
                    $dayExceptions,
                );
            }
        }

        return $result;
    }

    /**
     * Дати від $from до $to включно (Y-m-d).
     *
     * @return list<string>
     */
    public static function dates(string $from, string $to): array
    {
        $dates = [];

        for ($day = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC'); $day !== null && $day->toDateString() <= $to; $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * Версії шаблону майстрів, що діють хоча б один день діапазону.
     *
     * @param  list<string>  $staffIds
     * @return Collection<int, ScheduleTemplate>
     */
    private function templates(array $staffIds, string $from, string $to): Collection
    {
        return ScheduleTemplate::query()
            ->with('intervals')
            ->whereIn('staff_id', $staffIds)
            ->where('valid_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))
            ->orderBy('valid_from')
            ->get();
    }

    /**
     * Винятки майстрів, що зачіпають діапазон, у порядку пріоритету: пізніше створений — пізніше накладається.
     * created_at — до секунди, тож у межах секунди порядок дає uuidv7 у id (арх. 4.12).
     *
     * @param  list<string>  $staffIds
     * @return Collection<int, ScheduleException>
     */
    private function exceptions(array $staffIds, string $from, string $to): Collection
    {
        return ScheduleException::query()
            ->with('intervals')
            ->whereIn('staff_id', $staffIds)
            ->where('date_from', '<=', $to)
            ->where('date_to', '>=', $from)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  iterable<ScheduleTemplateInterval|ScheduleExceptionInterval>  $intervals
     * @return list<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>
     */
    private static function intervalsOf(iterable $intervals): array
    {
        $result = [];

        foreach ($intervals as $interval) {
            $result[] = [
                'weekday' => $interval->weekday,
                'start' => $interval->start_time,
                'end' => $interval->end_time,
                'kind' => $interval->kind,
            ];
        }

        return $result;
    }
}

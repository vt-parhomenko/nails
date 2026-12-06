<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Data\ScheduleExceptionView;
use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Data\WeeklyTemplateView;
use App\Modules\Scheduling\Models\ScheduleException;
use App\Modules\Scheduling\Models\ScheduleExceptionInterval;
use App\Modules\Scheduling\Models\ScheduleTemplate;
use App\Modules\Scheduling\Models\ScheduleTemplateInterval;
use Carbon\CarbonImmutable;

/**
 * Читання розкладу для API майстра (арх. 7.4): версії тижневого шаблону й винятки майстра. Працює в транзакції
 * тенанта (RLS і TenantScope — лише поточний тенант).
 */
final class ScheduleViews
{
    /**
     * Чинна й майбутні версії шаблону (минулі — історія, її видно в журналі змін) за valid_from.
     *
     * @return list<WeeklyTemplateView>
     */
    public function templates(string $staffId, string $today): array
    {
        return array_values(ScheduleTemplate::query()
            ->with('intervals')
            ->where('staff_id', $staffId)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
            ->orderBy('valid_from')
            ->get()
            ->map(fn (ScheduleTemplate $template): WeeklyTemplateView => new WeeklyTemplateView(
                id: $template->id,
                staffId: $template->staff_id,
                validFrom: $template->valid_from->toDateString(),
                validTo: $template->valid_to?->toDateString(),
                intervals: self::intervals($template->intervals),
            ))
            ->all());
    }

    /**
     * Винятки майстра, що зачіпають період from–to (включно), за датою початку, далі в порядку створення
     * (пізніший має пріоритет).
     *
     * @return list<ScheduleExceptionView>
     */
    public function exceptions(string $staffId, string $from, string $to): array
    {
        return array_values(ScheduleException::query()
            ->with('intervals')
            ->where('staff_id', $staffId)
            ->where('date_from', '<=', $to)
            ->where('date_to', '>=', $from)
            ->orderBy('date_from')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (ScheduleException $exception): ScheduleExceptionView => self::exceptionView($exception))
            ->all());
    }

    public function exception(string $staffId, string $exceptionId): ?ScheduleExceptionView
    {
        $exception = ScheduleException::query()->with('intervals')->where('staff_id', $staffId)->find($exceptionId);

        return $exception === null ? null : self::exceptionView($exception);
    }

    private static function exceptionView(ScheduleException $exception): ScheduleExceptionView
    {
        return new ScheduleExceptionView(
            id: $exception->id,
            staffId: $exception->staff_id,
            dateFrom: $exception->date_from->toDateString(),
            dateTo: $exception->date_to->toDateString(),
            mode: $exception->mode,
            note: $exception->note,
            source: $exception->source,
            intervals: self::intervals($exception->intervals),
            createdAt: CarbonImmutable::instance($exception->created_at ?? CarbonImmutable::now()),
            version: $exception->version,
        );
    }

    /**
     * @param  iterable<ScheduleTemplateInterval|ScheduleExceptionInterval>  $intervals
     * @return list<ScheduleInterval>
     */
    private static function intervals(iterable $intervals): array
    {
        $result = [];

        foreach ($intervals as $interval) {
            $result[] = ScheduleInterval::fromRow($interval->weekday, $interval->start_time, $interval->end_time, $interval->kind);
        }

        return ScheduleInterval::sorted($result);
    }
}

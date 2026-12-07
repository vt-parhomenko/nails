<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Availability\Intervals;
use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\IntervalKind;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Доменні правила розкладу (арх. 4.4), спільні для API й майбутнього PlanExecutor агента: Actions перевіряють їх
 * самі, тож ті самі правила діють для будь-якого викликача. Помилки — ValidationException з ключами полів запиту
 * (intervals.N.start тощо), як 422 validation_failed.
 *
 * - Час інтервалу — HH:MM від 00:00 до 24:00, кінець пізніше за початок (без змін через опівніч).
 * - Інтервали одного типу, що діють того самого дня тижня (weekday = null — щодня), не перетинаються: інакше
 *   «щодня 10–18, а в п'ятницю 13–17» мовчки склеїлося б у 10–18.
 * - Перерва — у межах робочого часу свого дня (шаблон і replace): перерва поза роботою нічого не означає.
 * - Режими винятків: day_off — без інтервалів; add_work — лише робочі, add_break — лише перерви, обидва — хоча б один.
 */
final class ScheduleValidation
{
    /** Найдовший виняток: рік (366 дат). */
    public const int MAX_EXCEPTION_DAYS = 366;

    /** Наскільки далеко вперед можна планувати розклад (днів від сьогодні). */
    public const int MAX_DAYS_AHEAD = 730;

    private const string TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$|^24:00$/D';

    /**
     * Сьогоднішня дата в часовому поясі тенанта (Y-m-d).
     */
    public static function today(string $timezone): string
    {
        return CarbonImmutable::now($timezone)->toDateString();
    }

    /**
     * Дата не раніше сьогодні й не далі MAX_DAYS_AHEAD днів.
     *
     * @throws ValidationException
     */
    public static function assertUpcoming(string $date, string $today, string $field): void
    {
        if ($date < $today) {
            throw ValidationException::withMessages([$field => __('scheduling.date_in_past')]);
        }

        if ($date > CarbonImmutable::parse($today)->addDays(self::MAX_DAYS_AHEAD)->toDateString()) {
            throw ValidationException::withMessages([$field => __('scheduling.date_too_far', ['days' => self::MAX_DAYS_AHEAD])]);
        }
    }

    /**
     * Період винятку: кінець не раніше початку, щонайбільше MAX_EXCEPTION_DAYS дат.
     *
     * @throws ValidationException
     */
    public static function assertExceptionPeriod(string $dateFrom, string $dateTo): void
    {
        if ($dateTo < $dateFrom) {
            throw ValidationException::withMessages(['date_to' => __('scheduling.date_to_before_from')]);
        }

        if (CarbonImmutable::parse($dateFrom)->diffInDays(CarbonImmutable::parse($dateTo)) >= self::MAX_EXCEPTION_DAYS) {
            throw ValidationException::withMessages(['date_to' => __('scheduling.exception_too_long', ['days' => self::MAX_EXCEPTION_DAYS])]);
        }
    }

    /**
     * Інтервали тижневого шаблону: день тижня обов'язковий.
     *
     * @param  list<ScheduleInterval>  $intervals
     *
     * @throws ValidationException
     */
    public static function assertTemplate(array $intervals, string $field = 'intervals'): void
    {
        $errors = [];

        foreach ($intervals as $index => $interval) {
            if ($interval->weekday === null) {
                $errors["{$field}.{$index}.weekday"] = (string) __('scheduling.weekday_required');
            }
        }

        self::throwIf($errors + self::shapeErrors($intervals, $field, breaksInsideWork: true));
    }

    /**
     * Інтервали винятку для його режиму.
     *
     * @param  list<ScheduleInterval>  $intervals
     *
     * @throws ValidationException
     */
    public static function assertException(ExceptionMode $mode, array $intervals, string $field = 'intervals'): void
    {
        if (! $mode->allowsIntervals() && $intervals !== []) {
            throw ValidationException::withMessages([$field => __('scheduling.day_off_without_intervals')]);
        }

        if ($mode->requiresIntervals() && $intervals === []) {
            throw ValidationException::withMessages([$field => __('scheduling.intervals_required')]);
        }

        $errors = [];
        $only = $mode->onlyKind();

        foreach ($intervals as $index => $interval) {
            if ($only !== null && $interval->kind !== $only) {
                $errors["{$field}.{$index}.kind"] = (string) __($only === IntervalKind::Work ? 'scheduling.only_work' : 'scheduling.only_breaks');
            }
        }

        self::throwIf($errors + self::shapeErrors($intervals, $field, breaksInsideWork: $mode === ExceptionMode::Replace));
    }

    /**
     * @param  list<ScheduleInterval>  $intervals
     * @return array<string, string>
     */
    private static function shapeErrors(array $intervals, string $field, bool $breaksInsideWork): array
    {
        $errors = [];

        foreach ($intervals as $index => $interval) {
            if (preg_match(self::TIME, $interval->start) !== 1 || $interval->start === '24:00') {
                $errors["{$field}.{$index}.start"] = (string) __('scheduling.time_format');
            } elseif (preg_match(self::TIME, $interval->end) !== 1) {
                $errors["{$field}.{$index}.end"] = (string) __('scheduling.time_format');
            } elseif ($interval->endMinutes() <= $interval->startMinutes()) {
                $errors["{$field}.{$index}.end"] = (string) __('scheduling.end_after_start');
            } elseif ($interval->weekday !== null && ($interval->weekday < 1 || $interval->weekday > 7)) {
                $errors["{$field}.{$index}.weekday"] = (string) __('scheduling.weekday_range');
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        foreach (range(1, 7) as $weekday) {
            foreach ([IntervalKind::Work, IntervalKind::Break] as $kind) {
                $rows = array_filter($intervals, static fn (ScheduleInterval $i): bool => $i->kind === $kind && $i->appliesTo($weekday));
                uasort($rows, static fn (ScheduleInterval $a, ScheduleInterval $b): int => $a->startMinutes() <=> $b->startMinutes());
                $previousEnd = null;

                foreach ($rows as $index => $row) {
                    if ($previousEnd !== null && $row->startMinutes() < $previousEnd) {
                        $errors["{$field}.{$index}"] = (string) __('scheduling.intervals_overlap');
                    }

                    $previousEnd = max($previousEnd ?? 0, $row->endMinutes());
                }
            }
        }

        if ($breaksInsideWork) {
            foreach ($intervals as $index => $interval) {
                if ($interval->kind === IntervalKind::Break && ! self::insideWork($interval, $intervals)) {
                    $errors["{$field}.{$index}"] ??= (string) __('scheduling.break_outside_work');
                }
            }
        }

        return $errors;
    }

    /**
     * Перерва з днем тижня — у робочому часі цього дня (рядки дня й щоденні); щоденна перерва — у щоденному робочому
     * часі, бо діє кожного дня.
     *
     * @param  list<ScheduleInterval>  $intervals
     */
    private static function insideWork(ScheduleInterval $break, array $intervals): bool
    {
        $work = [];

        foreach ($intervals as $interval) {
            if ($interval->kind === IntervalKind::Work
                && ($interval->weekday === null || ($break->weekday !== null && $interval->weekday === $break->weekday))) {
                $work[] = [$interval->startMinutes(), $interval->endMinutes()];
            }
        }

        foreach (Intervals::union($work) as [$lo, $hi]) {
            if ($break->startMinutes() >= $lo && $break->endMinutes() <= $hi) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $errors
     *
     * @throws ValidationException
     */
    private static function throwIf(array $errors): void
    {
        if ($errors !== []) {
            ksort($errors, SORT_NATURAL);

            throw ValidationException::withMessages($errors);
        }
    }
}

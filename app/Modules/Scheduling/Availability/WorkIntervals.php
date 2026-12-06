<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\IntervalKind;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * workIntervals (арх. 6.2): робочий час майстра на локальну дату — тижневий шаблон, поверх якого по черзі
 * накладено винятки цієї дати (задача 1.2.2).
 *
 *   base = intervalsFor(шаблон, день тижня)                  // ∪ робочих − ∪ перерв
 *   для кожного винятку дати в порядку створення (пізніший має пріоритет):
 *     day_off   → base = ∅
 *     replace   → base = intervalsFor(виняток, день тижня)    // немає рядків на цей день — вихідний
 *     add_work  → base = base ∪ робочі рядки винятку
 *     add_break → base = base − перерви винятку
 *
 * Рядок винятку з weekday = null діє кожного дня періоду, з weekday — лише в цей день тижня. Усе рахується
 * в хвилинах локальної доби; потім кожна межа переводиться в UTC через Carbon із часовим поясом тенанта, тож
 * перехід на літній і зимовий час враховано. Результат — напіввідкриті проміжки [lo, hi) в epoch-секундах
 * за зростанням, без перетинів.
 *
 * Для календаря (dayPlan) рахуються ще й перерви: «повний» робочий час (робочі рядки шаблону чи replace плюс
 * add_work) мінус ефективний. Тож перерва — лише в межах робочого часу, зокрема add_break; add_work поверх перерви
 * її прибирає.
 */
final class WorkIntervals
{
    /**
     * @param  iterable<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>  $intervals  інтервали версії шаблону
     * @param  string  $date  локальна дата тенанта, Y-m-d
     * @param  iterable<array{mode: ExceptionMode, intervals: iterable<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>}>  $exceptions
     *                                                                                                                                                           винятки, що діють цієї дати, у порядку створення
     * @return list<array{int, int}>
     */
    public function forDate(iterable $intervals, string $date, string $timezone, iterable $exceptions = []): array
    {
        return $this->dayPlan($intervals, $date, $timezone, $exceptions)['work'];
    }

    /**
     * Робочий день: work — ефективні робочі проміжки (як forDate), breaks — перерви в межах робочого часу. Обидва
     * списки — [lo, hi) в epoch-секундах за зростанням.
     *
     * @param  iterable<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>  $intervals  інтервали версії шаблону
     * @param  string  $date  локальна дата тенанта, Y-m-d
     * @param  iterable<array{mode: ExceptionMode, intervals: iterable<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>}>  $exceptions
     *                                                                                                                                                           винятки, що діють цієї дати, у порядку створення
     * @return array{work: list<array{int, int}>, breaks: list<array{int, int}>}
     */
    public function dayPlan(iterable $intervals, string $date, string $timezone, iterable $exceptions = []): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);

        if ($day === null || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("Invalid local date [{$date}].");
        }

        $weekday = $day->dayOfWeekIso;
        [$work, $breaks] = self::rows($intervals, $weekday);
        // gross — робочий час без перерв, effective — з перервами.
        $gross = $work;
        $effective = Intervals::subtract($work, $breaks);

        foreach ($exceptions as $exception) {
            [$work, $breaks] = self::rows($exception['intervals'], $weekday);

            switch ($exception['mode']) {
                case ExceptionMode::DayOff:
                    $gross = $effective = [];
                    break;
                case ExceptionMode::Replace:
                    $gross = $work;
                    $effective = Intervals::subtract($work, $breaks);
                    break;
                case ExceptionMode::AddWork:
                    $gross = Intervals::union([...$gross, ...$work]);
                    $effective = Intervals::union([...$effective, ...$work]);
                    break;
                case ExceptionMode::AddBreak:
                    $effective = Intervals::subtract($effective, $breaks);
                    break;
            }
        }

        return [
            'work' => self::toTimestamps($day, $effective),
            // Перерви, що виходять за робочий час, обрізаються: поза роботою перерва нічого не означає.
            'breaks' => self::toTimestamps($day, Intervals::subtract($gross, $effective)),
        ];
    }

    /**
     * Робочі рядки й перерви, що діють у цей день тижня (weekday = null — щодня), кожен список — union().
     *
     * @param  iterable<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>  $intervals
     * @return array{list<array{int, int}>, list<array{int, int}>} хвилини від початку локальної доби
     */
    private static function rows(iterable $intervals, int $weekday): array
    {
        $work = [];
        $breaks = [];

        foreach ($intervals as $interval) {
            if ($interval['weekday'] !== null && $interval['weekday'] !== $weekday) {
                continue;
            }

            $range = [self::minutes($interval['start']), self::minutes($interval['end'])];

            if ($interval['kind'] === IntervalKind::Break) {
                $breaks[] = $range;
            } else {
                $work[] = $range;
            }
        }

        return [Intervals::union($work), Intervals::union($breaks)];
    }

    /**
     * @param  list<array{int, int}>  $local  хвилини від початку локальної доби
     * @return list<array{int, int}>
     */
    private static function toTimestamps(CarbonImmutable $day, array $local): array
    {
        $result = [];

        foreach ($local as [$from, $to]) {
            $lo = self::toTimestamp($day, $from);
            $hi = self::toTimestamp($day, $to);

            // Межа в годині, якої немає (перехід на літній час), зсувається вперед і може «з'їсти» проміжок.
            if ($hi > $lo) {
                $result[] = [$lo, $hi];
            }
        }

        return $result;
    }

    /**
     * 'HH:MM[:SS]' → хвилини від початку доби (24:00 → 1440).
     */
    public static function minutes(string $time): int
    {
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/D', $time, $m) !== 1) {
            throw new InvalidArgumentException("Invalid time [{$time}].");
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    private static function toTimestamp(CarbonImmutable $day, int $minutes): int
    {
        return $day->setTime(intdiv($minutes, 60), $minutes % 60)->getTimestamp();
    }
}

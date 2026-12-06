<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Scheduling\Enums\IntervalKind;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * workIntervals (арх. 6.2) для версії 0: лише тижневий шаблон, без винятків (винятки — задача 1.2.2).
 *
 * intervalsFor(шаблон, день тижня) = ∪ робочих інтервалів − ∪ перерв, у локальному часі тенанта; потім кожна межа
 * переводиться в UTC через Carbon із часовим поясом тенанта, тож перехід на літній і зимовий час враховано.
 * Результат — напіввідкриті проміжки [lo, hi) в epoch-секундах за зростанням, без перетинів.
 */
final class WorkIntervals
{
    /**
     * @param  iterable<array{weekday: int, start: string, end: string, kind: IntervalKind}>  $intervals  інтервали версії шаблону
     * @param  string  $date  локальна дата тенанта, Y-m-d
     * @return list<array{int, int}>
     */
    public function forDate(iterable $intervals, string $date, string $timezone): array
    {
        return $this->dayPlan($intervals, $date, $timezone)['work'];
    }

    /**
     * Робочий день для календаря (GET /api/v1/calendar): work — ефективні робочі проміжки (як forDate), breaks —
     * перерви в межах робочого часу. Обидва списки — [lo, hi) в epoch-секундах за зростанням.
     *
     * @param  iterable<array{weekday: int, start: string, end: string, kind: IntervalKind}>  $intervals  інтервали версії шаблону
     * @param  string  $date  локальна дата тенанта, Y-m-d
     * @return array{work: list<array{int, int}>, breaks: list<array{int, int}>}
     */
    public function dayPlan(iterable $intervals, string $date, string $timezone): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);

        if ($day === null || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("Invalid local date [{$date}].");
        }

        $work = [];
        $breaks = [];

        foreach ($intervals as $interval) {
            if ($interval['weekday'] !== $day->dayOfWeekIso) {
                continue;
            }

            $range = [self::minutes($interval['start']), self::minutes($interval['end'])];

            if ($interval['kind'] === IntervalKind::Break) {
                $breaks[] = $range;
            } else {
                $work[] = $range;
            }
        }

        $allWork = Intervals::union($work);
        $effective = Intervals::subtract($allWork, Intervals::union($breaks));

        return [
            'work' => self::toTimestamps($day, $effective),
            // Перерви, що виходять за робочий час, обрізаються: поза роботою перерва нічого не означає.
            'breaks' => self::toTimestamps($day, Intervals::subtract($allWork, $effective)),
        ];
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
    private static function minutes(string $time): int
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

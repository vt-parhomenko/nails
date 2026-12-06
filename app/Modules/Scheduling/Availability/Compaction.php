<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Scheduling\Data\ServiceSpec;

/**
 * Ущільнення вікон для клієнта (ТЗ «Нюанси щодо запису»; арх. 6.2, функція compact): з усіх вікон дня клієнт бачить
 * лише N найближчих до наявних записів, щоб у графіку майстра не було довгих пробілів; у дні без записів — перші N.
 *
 * Відстань gap(t) рахується в робочих хвилинах між зайнятістю нового запису [t − bb, t + D + ba) і найближчою
 * зайнятістю майстра того дня: 0 — впритул; перерви й час поза роботою не рахуються, тож вікно 14:00 після перерви
 * 13–14 і запису 12–13 вважається прилеглим. Чиста логіка без БД; моменти — epoch-секунди UTC.
 */
final class Compaction
{
    /**
     * gap(t) кожного кандидата в хвилинах; null — у майстра того дня немає зайнятостей.
     *
     * @param  list<int>  $starts  кандидати (SlotGrid)
     * @param  list<array{int, int}>  $occupied  зайнятості майстра, що зачіпають цю дату
     * @param  list<array{int, int}>  $work  робочий час дати (WorkIntervals: уже без перерв)
     * @return array<int, int|null> кандидат → gap
     */
    public static function gaps(array $starts, array $occupied, array $work, ServiceSpec $spec): array
    {
        $work = Intervals::union($work);
        $gaps = [];

        foreach ($starts as $start) {
            $own = [$start - $spec->bufferBeforeMin * 60, $start + ($spec->durationMin + $spec->bufferAfterMin) * 60];
            $gap = null;

            foreach ($occupied as $busy) {
                $minutes = self::workingMinutesBetween($own, $busy, $work);
                $gap = $gap === null ? $minutes : min($gap, $minutes);
            }

            $gaps[$start] = $gap;
        }

        return $gaps;
    }

    /**
     * Робочі хвилини між двома проміжками: міра часу між ними, що лежить у робочому часі. Проміжки, що торкаються
     * чи перетинаються, — 0. Секунди округлюються вниз до хвилини.
     *
     * @param  array{int, int}  $a
     * @param  array{int, int}  $b
     * @param  list<array{int, int}>  $work  результат Intervals::union()
     */
    public static function workingMinutesBetween(array $a, array $b, array $work): int
    {
        [$lo, $hi] = $a[1] <= $b[0] ? [$a[1], $b[0]] : [$b[1], $a[0]];

        if ($hi <= $lo) {
            return 0;
        }

        $seconds = 0;

        foreach ($work as [$workLo, $workHi]) {
            $seconds += max(0, min($hi, $workHi) - max($lo, $workLo));
        }

        return intdiv($seconds, 60);
    }

    /**
     * N вікон, які бачить клієнт (арх. 6.2): усі, якщо їх не більше N; перші N, якщо зайнятостей того дня немає
     * (усі gap — null); інакше N з найменшим gap (рівні — раніші), за зростанням часу.
     *
     * @param  list<int>  $starts  кандидати за зростанням (уже після мінімального часу до запису)
     * @param  array<int, int|null>  $gaps  результат gaps()
     * @return list<int>
     */
    public static function compact(array $starts, array $gaps, int $slots): array
    {
        if (count($starts) <= $slots) {
            return $starts;
        }

        $known = array_filter($starts, static fn (int $t): bool => ($gaps[$t] ?? null) !== null);

        if ($known === []) {
            return array_slice($starts, 0, $slots);
        }

        $ranked = $starts;
        usort($ranked, static fn (int $a, int $b): int => [$gaps[$a] ?? PHP_INT_MAX, $a] <=> [$gaps[$b] ?? PHP_INT_MAX, $b]);
        $chosen = array_slice($ranked, 0, $slots);
        sort($chosen);

        return $chosen;
    }
}

<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Scheduling\Data\ServiceSpec;
use InvalidArgumentException;

/**
 * Кандидати на початок запису за один день (арх. 6.2), без фільтрів аудиторії й без ущільнення.
 *
 * 1. Чужі зайнятості b розширюються на буфери нашої послуги: [b.lo − ba, b.hi + bb). Тоді достатньо, щоб ядро
 *    запису [t, t + D) лежало у вільному часі F = W − ∪blocked, і результат точно збігається з EXCLUDE у БД.
 * 2. Сітка з кроком step стартує заново з початку кожного вільного проміжку.
 * 3. Якщо вільний проміжок обриває зайнятість (а не кінець робочого часу), додається «хвіст впритул»:
 *    floor5min(f.hi − D), якщо він не раніше початку проміжку.
 *
 * Усі моменти — epoch-секунди UTC; робочий час — результат WorkIntervals, зайнятості — occupied записів.
 */
final class SlotGrid
{
    private const int TAIL_ROUNDING = 300;

    /**
     * @param  list<array{int, int}>  $work
     * @param  list<array{int, int}>  $occupied
     * @return list<int>
     */
    public function candidates(array $work, array $occupied, ServiceSpec $spec, int $stepMinutes): array
    {
        if ($spec->durationMin <= 0 || $stepMinutes <= 0) {
            throw new InvalidArgumentException('Service duration and slot step must be positive.');
        }

        $duration = $spec->durationMin * 60;
        $step = $stepMinutes * 60;

        $blocked = Intervals::union(array_map(
            static fn (array $b): array => [$b[0] - $spec->bufferAfterMin * 60, $b[1] + $spec->bufferBeforeMin * 60],
            $occupied,
        ));

        $starts = [];

        foreach (Intervals::subtractMarked(Intervals::union($work), $blocked) as [$lo, $hi, $endsAtOccupancy]) {
            for ($t = $lo; $t + $duration <= $hi; $t += $step) {
                $starts[] = $t;
            }

            if ($endsAtOccupancy) {
                $tail = intdiv($hi - $duration, self::TAIL_ROUNDING) * self::TAIL_ROUNDING;

                if ($tail >= $lo) {
                    $starts[] = $tail;
                }
            }
        }

        $starts = array_values(array_unique($starts));
        sort($starts);

        return $starts;
    }
}

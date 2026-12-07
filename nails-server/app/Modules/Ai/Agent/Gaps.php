<?php

namespace App\Modules\Ai\Agent;

/**
 * Проміжки часу як пари [початок, кінець) у секундах (Unix): вільні проміжки дня для get_day — робочий час мінус
 * перерви й зайнятість записів (з буферами).
 */
final class Gaps
{
    /**
     * @param  array<array{int, int}>  $base
     * @param  array<array{int, int}>  $cuts
     * @return list<array{int, int}> за зростанням, без порожніх
     */
    public static function subtract(array $base, array $cuts): array
    {
        $result = self::normalize($base);

        foreach (self::normalize($cuts) as [$cutStart, $cutEnd]) {
            $next = [];

            foreach ($result as [$start, $end]) {
                if ($cutEnd <= $start || $cutStart >= $end) {
                    $next[] = [$start, $end];

                    continue;
                }

                if ($cutStart > $start) {
                    $next[] = [$start, $cutStart];
                }

                if ($cutEnd < $end) {
                    $next[] = [$cutEnd, $end];
                }
            }

            $result = $next;
        }

        return $result;
    }

    /**
     * @param  array<array{int, int}>  $ranges
     * @return list<array{int, int}>
     */
    public static function normalize(array $ranges): array
    {
        $ranges = array_values(array_filter($ranges, static fn (array $r): bool => $r[1] > $r[0]));
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($ranges as [$start, $end]) {
            $last = count($merged) - 1;

            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /**
     * @param  array{int, int}  $a
     * @param  array{int, int}  $b
     */
    public static function overlaps(array $a, array $b): bool
    {
        return $a[0] < $b[1] && $b[0] < $a[1];
    }
}

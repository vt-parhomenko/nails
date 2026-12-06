<?php

namespace App\Modules\Scheduling\Availability;

/**
 * Операції над напіввідкритими проміжками [lo, hi) цілих чисел (хвилини доби або epoch-секунди).
 */
final class Intervals
{
    /**
     * Об'єднання: відсортовані проміжки без перетинів; суміжні [a, b) і [b, c) зливаються в [a, c).
     *
     * @param  list<array{int, int}>  $ranges
     * @return list<array{int, int}>
     */
    public static function union(array $ranges): array
    {
        $ranges = array_values(array_filter($ranges, static fn (array $r): bool => $r[1] > $r[0]));
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);

        $result = [];

        foreach ($ranges as [$lo, $hi]) {
            $last = array_key_last($result);

            if ($last !== null && $lo <= $result[$last][1]) {
                $result[$last][1] = max($result[$last][1], $hi);
            } else {
                $result[] = [$lo, $hi];
            }
        }

        return $result;
    }

    /**
     * Різниця $from − $remove. Обидва списки — результат union().
     *
     * @param  list<array{int, int}>  $from
     * @param  list<array{int, int}>  $remove
     * @return list<array{int, int}>
     */
    public static function subtract(array $from, array $remove): array
    {
        return array_map(
            static fn (array $segment): array => [$segment[0], $segment[1]],
            self::subtractMarked($from, $remove),
        );
    }

    /**
     * Різниця з позначкою для кожного шматка: чи обірвав його кінець проміжок із $remove (true), чи це кінець
     * проміжку з $from (false). Алгоритм слотів ставить «хвіст впритул» лише перед зайнятістю, а не перед кінцем
     * робочого дня (арх. 6.2).
     *
     * @param  list<array{int, int}>  $from
     * @param  list<array{int, int}>  $remove
     * @return list<array{int, int, bool}>
     */
    public static function subtractMarked(array $from, array $remove): array
    {
        $result = [];

        foreach ($from as [$lo, $hi]) {
            $cursor = $lo;

            foreach ($remove as [$removeLo, $removeHi]) {
                if ($removeHi <= $cursor) {
                    continue;
                }

                if ($removeLo >= $hi) {
                    break;
                }

                if ($removeLo > $cursor) {
                    $result[] = [$cursor, $removeLo, true];
                }

                $cursor = max($cursor, $removeHi);

                if ($cursor >= $hi) {
                    break;
                }
            }

            if ($cursor < $hi) {
                $result[] = [$cursor, $hi, false];
            }
        }

        return $result;
    }
}

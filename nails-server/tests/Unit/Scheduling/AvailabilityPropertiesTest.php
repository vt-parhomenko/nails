<?php

use App\Modules\Scheduling\Availability\Compaction;
use App\Modules\Scheduling\Availability\Intervals;
use App\Modules\Scheduling\Availability\SlotGrid;
use App\Modules\Scheduling\Data\ServiceSpec;

/*
 * Property-based інваріанти алгоритму вільних слотів (арх. 6.6, задача 1.2.4, «≥ 1000 випадкових днів»): сітка
 * (SlotGrid) і ущільнення (Compaction) на випадкових днях — кілька робочих інтервалів з перервами, випадкові
 * зайнятості з буферами (зокрема поза робочим часом), випадкові тривалість, буфери, крок і N.
 *
 * Генератор детермінований (mt_srand з фіксованим зерном): падіння відтворюється, а номер дня є в повідомленні.
 */

const PROPERTY_DAYS = 1500;

/**
 * Випадковий день: хвилини доби в секундах.
 *
 * @return array{work: list<array{int, int}>, occupied: list<array{int, int}>, spec: ServiceSpec, step: int, n: int}
 */
function randomAvailabilityDay(): array
{
    $minute = 60;
    $work = [];
    $cursor = mt_rand(6 * 12, 11 * 12) * 5;

    // 1–3 робочі інтервали з проміжками між ними (перерви).
    for ($i = mt_rand(1, 3); $i > 0 && $cursor < 22 * 60; $i--) {
        $end = min(24 * 60, $cursor + mt_rand(6, 60) * 5);
        $work[] = [$cursor * $minute, $end * $minute];
        $cursor = $end + mt_rand(1, 24) * 5;
    }

    // 0–6 зайнятостей будь-де в межах доби, зокрема поза роботою й з перетинами між собою.
    $occupied = [];

    for ($i = mt_rand(0, 6); $i > 0; $i--) {
        $start = mt_rand(0, 23 * 12) * 5;
        $occupied[] = [$start * $minute, min(24 * 60 + 120, $start + mt_rand(1, 36) * 5) * $minute];
    }

    $duration = mt_rand(3, 36) * 5;
    $spec = new ServiceSpec($duration, mt_rand(0, 6) * 5, mt_rand(0, 6) * 5, 0);
    $step = mt_rand(0, 2) === 0 ? $duration + $spec->bufferBeforeMin + $spec->bufferAfterMin : mt_rand(1, 24) * 5;

    return ['work' => $work, 'occupied' => $occupied, 'spec' => $spec, 'step' => $step, 'n' => mt_rand(1, 6)];
}

it('keeps every invariant of the slot algorithm on '.PROPERTY_DAYS.' random days', function () {
    mt_srand(20261207);
    $grid = new SlotGrid;
    $checked = 0;
    $withBookings = 0;

    for ($day = 1; $day <= PROPERTY_DAYS; $day++) {
        ['work' => $work, 'occupied' => $occupied, 'spec' => $spec, 'step' => $step, 'n' => $n] = randomAvailabilityDay();
        $starts = $grid->candidates($work, $occupied, $spec, $step);
        $gaps = Compaction::gaps($starts, $occupied, $work, $spec);
        $compact = Compaction::compact($starts, $gaps, $n);
        $at = "day #{$day}";

        // Кандидати — за зростанням, без повторів.
        $sorted = $starts;
        sort($sorted);
        expect($starts)->toBe(array_values(array_unique($sorted)), $at);

        foreach ($starts as $t) {
            $core = [$t, $t + $spec->durationMin * 60];
            $own = [$t - $spec->bufferBeforeMin * 60, $core[1] + $spec->bufferAfterMin * 60];

            // Ядро запису завжди в робочому часі (в одному робочому проміжку).
            expect(Intervals::subtract([$core], Intervals::union($work)))->toBe([], "{$at}: core outside working time");

            // Жоден кандидат (разом зі своїми буферами) не перетинається із зайнятостями.
            foreach ($occupied as $busy) {
                expect($own[1] <= $busy[0] || $busy[1] <= $own[0])->toBeTrue("{$at}: overlaps an occupancy");
            }
        }

        // |compact| ≤ N, compact ⊆ кандидатів, за зростанням.
        expect(count($compact))->toBeLessThanOrEqual($n, $at)
            ->and(array_diff($compact, $starts))->toBe([], $at);
        $sortedCompact = $compact;
        sort($sortedCompact);
        expect($compact)->toBe($sortedCompact, $at);

        if ($occupied === []) {
            // Порожній день — перші N.
            expect($compact)->toBe(array_slice($starts, 0, $n), "{$at}: empty day");
        } elseif (count($starts) > $n) {
            $withBookings++;
            // Кожне обране вікно не далі від записів, ніж будь-яке необране (N найближчих).
            $worstChosen = max(array_map(fn (int $t) => $gaps[$t], $compact));
            $bestSkipped = min(array_map(fn (int $t) => $gaps[$t], array_values(array_diff($starts, $compact))));
            expect($worstChosen)->toBeLessThanOrEqual($bestSkipped, "{$at}: not the nearest windows");
        } else {
            expect($compact)->toBe($starts, $at);
        }

        $checked++;
    }

    // Генератор справді дає і дні з записами, де ущільнення щось відкидає.
    expect($checked)->toBe(PROPERTY_DAYS)->and($withBookings)->toBeGreaterThan(200);
});

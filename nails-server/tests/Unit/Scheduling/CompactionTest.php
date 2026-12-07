<?php

use App\Modules\Scheduling\Availability\Compaction;
use App\Modules\Scheduling\Availability\SlotGrid;
use App\Modules\Scheduling\Data\ServiceSpec;

/*
 * Ущільнення в робочих хвилинах (арх. 6.2, функція compact; задача 1.2.4). Моменти — секунди від початку доби
 * для наочності (функції працюють з будь-якими цілими, у рушії — epoch-секундами).
 */

function compactionAt(string $time): int
{
    [$h, $m] = explode(':', $time);

    return ((int) $h * 60 + (int) $m) * 60;
}

/**
 * @param  list<int>  $seconds
 * @return list<string>
 */
function compactionTimes(array $seconds): array
{
    return array_map(fn (int $s) => sprintf('%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60)), $seconds);
}

/**
 * Вікна, які бачить клієнт: сітка дня 9–18 (перерви — $breaks), записи $booked (по 60 хв), ущільнення до $n.
 *
 * @param  list<string>  $booked
 * @param  list<array{string, string}>  $work
 * @return list<string>
 */
function compactedDay(array $booked, int $n = 3, array $work = [['09:00', '18:00']], ?ServiceSpec $spec = null): array
{
    $spec ??= new ServiceSpec(60, 0, 0, 0);
    $work = array_map(fn (array $w) => [compactionAt($w[0]), compactionAt($w[1])], $work);
    $occupied = array_map(fn (string $t) => [compactionAt($t), compactionAt($t) + 3600], $booked);
    $starts = (new SlotGrid)->candidates($work, $occupied, $spec, $spec->durationMin + $spec->bufferBeforeMin + $spec->bufferAfterMin);

    return compactionTimes(Compaction::compact($starts, Compaction::gaps($starts, $occupied, $work, $spec), $n));
}

it('follows the example of the specification: 9, 10, 11 → after 10 → 9, 11, 12 → after 9 → 11, 12, 13', function () {
    expect(compactedDay([]))->toBe(['09:00', '10:00', '11:00'])
        ->and(compactedDay(['10:00']))->toBe(['09:00', '11:00', '12:00'])
        ->and(compactedDay(['10:00', '09:00']))->toBe(['11:00', '12:00', '13:00']);
});

it('keeps the windows next to every booking of the day (case 5 of arch 6.6)', function () {
    expect(compactedDay(['09:00', '10:00', '11:00']))->toBe(['12:00', '13:00', '14:00'])
        ->and(compactedDay(['09:00', '10:00', '11:00', '15:00']))->toBe(['12:00', '14:00', '16:00']);
});

it('counts working minutes only: a window after the lunch break next to a booking is adjacent', function () {
    // Перерва 13–14 і запис 12:00 → 11:00 і 14:00 прилеглі, далі 10:00 (60 хв) раніше за 15:00 (теж 60).
    expect(compactedDay(['12:00'], work: [['09:00', '13:00'], ['14:00', '18:00']]))->toBe(['10:00', '11:00', '14:00']);
});

it('returns all candidates when there are no more than N and the first N of an empty day', function () {
    expect(compactedDay(['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00']))->toBe(['16:00', '17:00'])
        ->and(compactedDay([], 5))->toBe(['09:00', '10:00', '11:00', '12:00', '13:00'])
        ->and(Compaction::compact([], [], 3))->toBe([]);
});

it('measures the gap between the occupancies including the buffers of the new booking', function () {
    $spec = new ServiceSpec(60, 15, 15, 0);
    $work = [[compactionAt('09:00'), compactionAt('18:00')]];
    $busy = [[compactionAt('12:00'), compactionAt('13:00')]];

    // Запис 10:30 з буферами займає 10:15–11:45: до 12:00 лишається 15 робочих хвилин; 13:15 — займає з 13:00, впритул.
    expect(Compaction::gaps([compactionAt('10:30'), compactionAt('13:15'), compactionAt('15:00')], $busy, $work, $spec))
        ->toBe([compactionAt('10:30') => 15, compactionAt('13:15') => 0, compactionAt('15:00') => 105])
        ->and(Compaction::gaps([compactionAt('10:30')], [], $work, $spec))->toBe([compactionAt('10:30') => null]);
});

it('counts only working time between two ranges, in whole minutes, in either order', function () {
    $work = [[compactionAt('09:00'), compactionAt('13:00')], [compactionAt('14:00'), compactionAt('18:00')]];

    expect(Compaction::workingMinutesBetween([compactionAt('09:00'), compactionAt('10:00')], [compactionAt('15:00'), compactionAt('16:00')], $work))->toBe(240)
        ->and(Compaction::workingMinutesBetween([compactionAt('15:00'), compactionAt('16:00')], [compactionAt('09:00'), compactionAt('10:00')], $work))->toBe(240)
        ->and(Compaction::workingMinutesBetween([compactionAt('09:00'), compactionAt('10:00')], [compactionAt('10:00'), compactionAt('11:00')], $work))->toBe(0)
        ->and(Compaction::workingMinutesBetween([compactionAt('09:00'), compactionAt('11:00')], [compactionAt('10:00'), compactionAt('12:00')], $work))->toBe(0)
        // Поза роботою (після 18:00) хвилини не рахуються.
        ->and(Compaction::workingMinutesBetween([compactionAt('17:00'), compactionAt('18:00')], [compactionAt('20:00'), compactionAt('21:00')], $work))->toBe(0)
        ->and(Compaction::workingMinutesBetween([0, 30], [119, 200], [[0, 200]]))->toBe(1);
});

it('prefers the earlier window between two with the same gap', function () {
    $starts = [100, 200, 300, 400];

    expect(Compaction::compact($starts, [100 => 60, 200 => 0, 300 => 60, 400 => 0], 3))->toBe([100, 200, 400]);
});

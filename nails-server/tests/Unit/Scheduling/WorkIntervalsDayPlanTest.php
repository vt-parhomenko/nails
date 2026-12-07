<?php

use App\Modules\Scheduling\Availability\WorkIntervals;
use App\Modules\Scheduling\Enums\IntervalKind;
use Carbon\CarbonImmutable;

/*
 * WorkIntervals::dayPlan() для календаря (задача 1.1.8): ефективний робочий час і перерви в його межах.
 */

function localRanges(array $ranges): array
{
    return array_map(fn (array $r): string => CarbonImmutable::createFromTimestamp($r[0], 'Europe/Kyiv')->format('H:i')
        .'-'.CarbonImmutable::createFromTimestamp($r[1], 'Europe/Kyiv')->format('H:i'), $ranges);
}

it('splits a working day by breaks and clips breaks to working time', function () {
    $intervals = [
        ['weekday' => 1, 'start' => '09:00:00', 'end' => '13:00:00', 'kind' => IntervalKind::Work],
        ['weekday' => 1, 'start' => '12:00:00', 'end' => '18:00:00', 'kind' => IntervalKind::Work],
        ['weekday' => 1, 'start' => '08:00:00', 'end' => '09:30:00', 'kind' => IntervalKind::Break],
        ['weekday' => 1, 'start' => '13:00:00', 'end' => '14:00:00', 'kind' => IntervalKind::Break],
        ['weekday' => 2, 'start' => '10:00:00', 'end' => '11:00:00', 'kind' => IntervalKind::Work],
    ];

    // 07.12.2026 — понеділок.
    $plan = (new WorkIntervals)->dayPlan($intervals, '2026-12-07', 'Europe/Kyiv');

    expect(localRanges($plan['work']))->toBe(['09:30-13:00', '14:00-18:00'])
        ->and(localRanges($plan['breaks']))->toBe(['09:00-09:30', '13:00-14:00'])
        ->and((new WorkIntervals)->forDate($intervals, '2026-12-07', 'Europe/Kyiv'))->toBe($plan['work']);
});

it('gives an empty plan on a day without intervals', function () {
    expect((new WorkIntervals)->dayPlan([], '2026-12-06', 'Europe/Kyiv'))->toBe(['work' => [], 'breaks' => []]);
});

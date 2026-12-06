<?php

use App\Modules\Scheduling\Availability\Intervals;
use App\Modules\Scheduling\Availability\SlotGrid;
use App\Modules\Scheduling\Availability\WorkIntervals;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Enums\IntervalKind;
use Carbon\CarbonImmutable;

/*
 * Чисті частини AvailabilityEngine v0 (арх. 6.2): операції над проміжками, сітка з хвостом, робочий час дня.
 * Моменти в SlotGrid — хвилини для наочності (функції працюють з будь-якими цілими, зазвичай epoch-секундами).
 */

function hm(string $time): int
{
    [$h, $m] = explode(':', $time);

    return ((int) $h * 60 + (int) $m) * 60;
}

/**
 * @param  list<int>  $seconds
 * @return list<string>
 */
function asHm(array $seconds): array
{
    return array_map(fn (int $s) => sprintf('%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60)), $seconds);
}

it('unions overlapping and adjacent ranges', function () {
    expect(Intervals::union([[5, 7], [1, 3], [3, 4], [6, 9], [10, 10]]))->toBe([[1, 4], [5, 9]]);
});

it('subtracts ranges and marks pieces cut by a removed range', function () {
    expect(Intervals::subtractMarked([[0, 10], [20, 30]], [[2, 4], [8, 12], [25, 30]]))
        ->toBe([[0, 2, true], [4, 8, true], [20, 25, true]])
        ->and(Intervals::subtract([[0, 10]], [[10, 12]]))->toBe([[0, 10]]);
});

it('builds the grid from the start of every free range and adds a tail before a booking', function () {
    $spec = new ServiceSpec(60, 0, 0, 0);

    // Робочий день 9–18, запис 10:30–11:30.
    $slots = (new SlotGrid)->candidates([[hm('09:00'), hm('18:00')]], [[hm('10:30'), hm('11:30')]], $spec, 60);

    expect(asHm($slots))->toBe(['09:00', '09:30', '11:30', '12:30', '13:30', '14:30', '15:30', '16:30']);
});

it('adds no tail before the end of the working day', function () {
    $slots = (new SlotGrid)->candidates([[hm('09:00'), hm('11:30')]], [], new ServiceSpec(60, 0, 0, 0), 60);

    expect(asHm($slots))->toBe(['09:00', '10:00']);
});

it('rounds the tail down to 5 minutes and drops it when it would start before the free range', function () {
    $spec = new ServiceSpec(50, 0, 0, 0);

    expect(asHm((new SlotGrid)->candidates([[hm('09:00'), hm('18:00')]], [[hm('10:47'), hm('12:00')]], $spec, 60)))
        ->toBe(['09:00', '09:55', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00'])
        ->and(asHm((new SlotGrid)->candidates([[hm('09:00'), hm('18:00')]], [[hm('09:40'), hm('17:00')]], $spec, 60)))
        ->toBe(['17:00']);
});

it('widens other bookings by the buffers of the requested service', function () {
    // bb = 15, ba = 30: запис 12–13 блокує [11:30, 13:15).
    $slots = (new SlotGrid)->candidates([[hm('09:00'), hm('15:00')]], [[hm('12:00'), hm('13:00')]], new ServiceSpec(60, 15, 30, 0), 105);

    expect(asHm($slots))->toBe(['09:00', '10:30', '13:15']);
});

it('rejects a non-positive duration or step', function () {
    expect(fn () => (new SlotGrid)->candidates([[0, 3600]], [], new ServiceSpec(60, 0, 0, 0), 0))
        ->toThrow(InvalidArgumentException::class);
});

it('turns weekly template intervals of a date into UTC ranges without breaks', function () {
    $intervals = [
        ['weekday' => 1, 'start' => '09:00:00', 'end' => '13:00:00', 'kind' => IntervalKind::Work],
        ['weekday' => 1, 'start' => '12:00:00', 'end' => '18:00:00', 'kind' => IntervalKind::Work],
        ['weekday' => 1, 'start' => '13:00:00', 'end' => '14:00:00', 'kind' => IntervalKind::Break],
        ['weekday' => 2, 'start' => '07:00:00', 'end' => '08:00:00', 'kind' => IntervalKind::Work],
    ];

    $ranges = (new WorkIntervals)->forDate($intervals, '2027-02-01', 'Europe/Kyiv');
    $utc = array_map(fn (array $r) => [
        CarbonImmutable::createFromTimestampUTC($r[0])->format('H:i'),
        CarbonImmutable::createFromTimestampUTC($r[1])->format('H:i'),
    ], $ranges);

    expect($utc)->toBe([['07:00', '11:00'], ['12:00', '16:00']])
        ->and((new WorkIntervals)->forDate($intervals, '2027-02-03', 'Europe/Kyiv'))->toBe([]);
});

it('works until midnight and through the spring DST gap', function () {
    $late = [['weekday' => 7, 'start' => '20:00:00', 'end' => '24:00:00', 'kind' => IntervalKind::Work]];
    $night = [['weekday' => 7, 'start' => '02:00:00', 'end' => '05:00:00', 'kind' => IntervalKind::Work]];

    [[$lo, $hi]] = (new WorkIntervals)->forDate($late, '2027-01-31', 'Europe/Kyiv');
    // 28.03.2027 о 03:00 годинник переводять на 04:00: з 02:00 до 05:00 минає лише 2 години.
    [[$nightLo, $nightHi]] = (new WorkIntervals)->forDate($night, '2027-03-28', 'Europe/Kyiv');

    expect($hi - $lo)->toBe(4 * 3600)
        ->and(CarbonImmutable::createFromTimestampUTC($hi)->toIso8601String())->toBe('2027-01-31T22:00:00+00:00')
        ->and($nightHi - $nightLo)->toBe(2 * 3600);
});

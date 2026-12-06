<?php

use App\Modules\Scheduling\Availability\WorkIntervals;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\IntervalKind;
use Carbon\CarbonImmutable;

/*
 * workIntervals з винятками розкладу (задача 1.2.2, арх. 6.2): усі режими, «пізніший виняток має пріоритет»,
 * рядки на кожен день і на день тижня, переходи на літній і зимовий час 2027 року.
 *
 * Шаблон: пн–пт 09:00–18:00 з перервою 13:00–14:00. 08.12.2026 — вівторок, 12.12.2026 — субота.
 */

/**
 * @return list<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>
 */
function weekdayTemplate(): array
{
    $rows = [];

    foreach (range(1, 5) as $weekday) {
        $rows[] = ['weekday' => $weekday, 'start' => '09:00:00', 'end' => '18:00:00', 'kind' => IntervalKind::Work];
        $rows[] = ['weekday' => $weekday, 'start' => '13:00:00', 'end' => '14:00:00', 'kind' => IntervalKind::Break];
    }

    return $rows;
}

/**
 * Виняток: рядки [weekday|null, 'HH:MM', 'HH:MM', 'work'|'break'].
 *
 * @param  list<array{int|null, string, string, string}>  $rows
 * @return array{mode: ExceptionMode, intervals: list<array{weekday: int|null, start: string, end: string, kind: IntervalKind}>}
 */
function scheduleException(ExceptionMode $mode, array $rows = []): array
{
    return ['mode' => $mode, 'intervals' => array_map(fn (array $r): array => [
        'weekday' => $r[0], 'start' => $r[1], 'end' => $r[2], 'kind' => IntervalKind::from($r[3]),
    ], $rows)];
}

/**
 * @param  list<array{mode: ExceptionMode, intervals: list<array<string, mixed>>}>  $exceptions
 * @return array{work: list<string>, breaks: list<string>} проміжки 'HH:MM-HH:MM' за Києвом
 */
function kyivPlan(string $date, array $exceptions, ?array $template = null): array
{
    $plan = (new WorkIntervals)->dayPlan($template ?? weekdayTemplate(), $date, 'Europe/Kyiv', $exceptions);
    $format = fn (array $ranges): array => array_map(fn (array $r): string => CarbonImmutable::createFromTimestamp($r[0], 'Europe/Kyiv')->format('H:i')
        .'-'.CarbonImmutable::createFromTimestamp($r[1], 'Europe/Kyiv')->format('H:i'), $ranges);

    return ['work' => $format($plan['work']), 'breaks' => $format($plan['breaks'])];
}

it('keeps the template on a day without exceptions', function () {
    expect(kyivPlan('2026-12-08', []))->toBe(['work' => ['09:00-13:00', '14:00-18:00'], 'breaks' => ['13:00-14:00']])
        ->and(kyivPlan('2026-12-12', []))->toBe(['work' => [], 'breaks' => []]);
});

it('applies each exception mode', function (array $exception, array $expected) {
    expect(kyivPlan('2026-12-08', [$exception]))->toBe($expected);
})->with([
    'day_off' => [
        fn () => scheduleException(ExceptionMode::DayOff),
        ['work' => [], 'breaks' => []],
    ],
    'replace: own hours and break instead of the template' => [
        fn () => scheduleException(ExceptionMode::Replace, [[null, '10:00', '18:00', 'work'], [null, '15:00', '15:30', 'break']]),
        ['work' => ['10:00-15:00', '15:30-18:00'], 'breaks' => ['15:00-15:30']],
    ],
    'replace: no rows for this weekday is a day off' => [
        fn () => scheduleException(ExceptionMode::Replace, [[5, '13:00', '17:00', 'work']]),
        ['work' => [], 'breaks' => []],
    ],
    'replace: no rows at all is a day off' => [
        fn () => scheduleException(ExceptionMode::Replace),
        ['work' => [], 'breaks' => []],
    ],
    'replace: a row for this weekday' => [
        fn () => scheduleException(ExceptionMode::Replace, [[2, '12:00', '16:00', 'work'], [5, '13:00', '17:00', 'work']]),
        ['work' => ['12:00-16:00'], 'breaks' => []],
    ],
    'add_work: longer evening' => [
        fn () => scheduleException(ExceptionMode::AddWork, [[null, '18:00', '20:00', 'work']]),
        ['work' => ['09:00-13:00', '14:00-20:00'], 'breaks' => ['13:00-14:00']],
    ],
    'add_work: over the lunch break' => [
        fn () => scheduleException(ExceptionMode::AddWork, [[null, '13:00', '14:00', 'work']]),
        ['work' => ['09:00-18:00'], 'breaks' => []],
    ],
    'add_work: another weekday changes nothing' => [
        fn () => scheduleException(ExceptionMode::AddWork, [[3, '18:00', '20:00', 'work']]),
        ['work' => ['09:00-13:00', '14:00-18:00'], 'breaks' => ['13:00-14:00']],
    ],
    'add_break: one-off busy hour' => [
        fn () => scheduleException(ExceptionMode::AddBreak, [[null, '15:00', '16:00', 'break']]),
        ['work' => ['09:00-13:00', '14:00-15:00', '16:00-18:00'], 'breaks' => ['13:00-14:00', '15:00-16:00']],
    ],
    'add_break: outside working hours means nothing' => [
        fn () => scheduleException(ExceptionMode::AddBreak, [[null, '19:00', '20:00', 'break']]),
        ['work' => ['09:00-13:00', '14:00-18:00'], 'breaks' => ['13:00-14:00']],
    ],
    'add_break: across the end of the day is clipped' => [
        fn () => scheduleException(ExceptionMode::AddBreak, [[null, '17:00', '19:00', 'break']]),
        ['work' => ['09:00-13:00', '14:00-17:00'], 'breaks' => ['13:00-14:00', '17:00-18:00']],
    ],
]);

it('gives working hours on a template day off through replace and add_work', function () {
    expect(kyivPlan('2026-12-12', [scheduleException(ExceptionMode::Replace, [[null, '10:00', '14:00', 'work']])]))
        ->toBe(['work' => ['10:00-14:00'], 'breaks' => []])
        ->and(kyivPlan('2026-12-12', [scheduleException(ExceptionMode::AddWork, [[6, '11:00', '15:00', 'work']])]))
        ->toBe(['work' => ['11:00-15:00'], 'breaks' => []]);
});

it('lets the later exception win', function (array $exceptions, array $expected) {
    expect(kyivPlan('2026-12-08', $exceptions))->toBe($expected);
})->with([
    'day off, then working after all' => [
        fn () => [scheduleException(ExceptionMode::DayOff), scheduleException(ExceptionMode::Replace, [[null, '12:00', '16:00', 'work']])],
        ['work' => ['12:00-16:00'], 'breaks' => []],
    ],
    'own hours, then a day off' => [
        fn () => [scheduleException(ExceptionMode::Replace, [[null, '12:00', '16:00', 'work']]), scheduleException(ExceptionMode::DayOff)],
        ['work' => [], 'breaks' => []],
    ],
    'busy hour, then working through it' => [
        fn () => [
            scheduleException(ExceptionMode::AddBreak, [[null, '15:00', '16:00', 'break']]),
            scheduleException(ExceptionMode::AddWork, [[null, '15:00', '16:00', 'work']]),
        ],
        ['work' => ['09:00-13:00', '14:00-18:00'], 'breaks' => ['13:00-14:00']],
    ],
    'extra hours, then busy inside them' => [
        fn () => [
            scheduleException(ExceptionMode::AddWork, [[null, '18:00', '21:00', 'work']]),
            scheduleException(ExceptionMode::AddBreak, [[null, '19:00', '20:00', 'break']]),
        ],
        ['work' => ['09:00-13:00', '14:00-19:00', '20:00-21:00'], 'breaks' => ['13:00-14:00', '19:00-20:00']],
    ],
    'replace drops an earlier busy hour' => [
        fn () => [
            scheduleException(ExceptionMode::AddBreak, [[null, '15:00', '16:00', 'break']]),
            scheduleException(ExceptionMode::Replace, [[null, '10:00', '18:00', 'work']]),
        ],
        ['work' => ['10:00-18:00'], 'breaks' => []],
    ],
    'busy hour after replace stays' => [
        fn () => [
            scheduleException(ExceptionMode::Replace, [[null, '10:00', '18:00', 'work']]),
            scheduleException(ExceptionMode::AddBreak, [[null, '15:00', '16:00', 'break']]),
        ],
        ['work' => ['10:00-15:00', '16:00-18:00'], 'breaks' => ['15:00-16:00']],
    ],
]);

it('converts exception hours to UTC across the switch to summer time on 2027-03-28', function () {
    // Неділя 28.03.2027: о 03:00 за Києвом годинник переводять на 04:00 (UTC+2 → UTC+3).
    $plan = (new WorkIntervals)->dayPlan([], '2027-03-28', 'Europe/Kyiv', [
        scheduleException(ExceptionMode::Replace, [[null, '01:00', '05:00', 'work'], [null, '10:00', '18:00', 'work']]),
        scheduleException(ExceptionMode::AddBreak, [[null, '14:00', '15:00', 'break']]),
    ]);
    $utc = fn (int $t): string => CarbonImmutable::createFromTimestampUTC($t)->format('Y-m-d H:i');

    // 01:00 ще за UTC+2, 05:00 — уже за UTC+3: насправді 3 години роботи.
    expect(array_map(fn (array $r): array => [$utc($r[0]), $utc($r[1])], $plan['work']))->toBe([
        ['2027-03-27 23:00', '2027-03-28 02:00'],
        ['2027-03-28 07:00', '2027-03-28 11:00'],
        ['2027-03-28 12:00', '2027-03-28 15:00'],
    ])->and(array_map(fn (array $r): array => [$utc($r[0]), $utc($r[1])], $plan['breaks']))->toBe([
        ['2027-03-28 11:00', '2027-03-28 12:00'],
    ]);
});

it('converts exception hours to UTC across the switch to winter time on 2027-10-31', function () {
    // Неділя 31.10.2027: о 04:00 за Києвом годинник переводять на 03:00 (UTC+3 → UTC+2).
    $plan = (new WorkIntervals)->dayPlan([], '2027-10-31', 'Europe/Kyiv', [
        scheduleException(ExceptionMode::AddWork, [[7, '01:00', '05:00', 'work'], [7, '10:00', '18:00', 'work']]),
    ]);
    $utc = fn (int $t): string => CarbonImmutable::createFromTimestampUTC($t)->format('Y-m-d H:i');

    // 01:00 ще за UTC+3, 05:00 — уже за UTC+2: насправді 5 годин роботи.
    expect(array_map(fn (array $r): array => [$utc($r[0]), $utc($r[1])], $plan['work']))->toBe([
        ['2027-10-30 22:00', '2027-10-31 03:00'],
        ['2027-10-31 08:00', '2027-10-31 16:00'],
    ]);
});

it('takes the template of a working day and a day off around the DST switches', function () {
    // Пт 26.03.2027 і пн 29.03.2027 — за шаблоном, але в різних зсувах; виняток day_off на пн.
    expect(kyivPlan('2027-03-26', []))->toBe(['work' => ['09:00-13:00', '14:00-18:00'], 'breaks' => ['13:00-14:00']])
        ->and(kyivPlan('2027-03-29', [scheduleException(ExceptionMode::DayOff)]))->toBe(['work' => [], 'breaks' => []])
        ->and((new WorkIntervals)->forDate(weekdayTemplate(), '2027-03-29', 'Europe/Kyiv')[0][0])
        ->toBe(CarbonImmutable::parse('2027-03-29 06:00', 'UTC')->getTimestamp());
});

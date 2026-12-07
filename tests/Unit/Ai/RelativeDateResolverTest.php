<?php

use App\Modules\Ai\Agent\RelativeDateResolver;
use Carbon\CarbonImmutable;

/*
 * Відносні дати агента майстра (задача 1.5.5, арх. 8.5.5, 6.3): календарна таблиця, «завтра / післязавтра», «в п'ятницю»,
 * «наступний тиждень», частини доби, «о шостій», дата за замовчуванням і момент локального часу — на переходах часу
 * 2027-03-28 і 2027-10-31 (Europe/Kyiv) і на зміні року. Критерій плану: тести на DST і зміну року зелені.
 */

const RDR_TZ = 'Europe/Kyiv';

function resolver(): RelativeDateResolver
{
    return new RelativeDateResolver(RDR_TZ);
}

function kyiv(string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, RDR_TZ);
}

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('resolves the phrases of the spec from Sunday 2026-12-06 10:15', function () {
    $now = kyiv('2026-12-06 10:15');

    expect(resolver()->relativeDay($now, 0))->toBe('2026-12-06')
        ->and(resolver()->relativeDay($now, 1))->toBe('2026-12-07')
        // «Післязавтра» = вт 2026-12-08 (арх. 8.5.5, 8.5.7 сценарій 2).
        ->and(resolver()->relativeDay($now, 2))->toBe('2026-12-08')
        // «Наступний тиждень» = 07–13.12 (сценарій 1).
        ->and(resolver()->nextWeek($now))->toBe(['2026-12-07', '2026-12-13'])
        ->and(resolver()->thisWeek($now))->toBe(['2026-11-30', '2026-12-06'])
        // «В п'ятницю» — найближча строго після сьогодні; «у неділю» в неділю — через тиждень.
        ->and(resolver()->nextWeekday($now, 5))->toBe('2026-12-11')
        ->and(resolver()->nextWeekday($now, 7))->toBe('2026-12-13');
});

it('labels the 14-day calendar with today, tomorrow and the weeks', function () {
    $rows = resolver()->calendar(kyiv('2026-12-06 10:15'), 14);

    expect($rows)->toHaveCount(14)
        ->and($rows[0])->toBe(['date' => '2026-12-06', 'weekday' => 7, 'labels' => ['today', 'this_week']])
        ->and($rows[1])->toBe(['date' => '2026-12-07', 'weekday' => 1, 'labels' => ['tomorrow', 'next_week']])
        ->and($rows[2])->toBe(['date' => '2026-12-08', 'weekday' => 2, 'labels' => ['day_after_tomorrow', 'next_week']])
        ->and($rows[7])->toBe(['date' => '2026-12-13', 'weekday' => 7, 'labels' => ['next_week']])
        ->and($rows[8])->toBe(['date' => '2026-12-14', 'weekday' => 1, 'labels' => []])
        ->and($rows[13]['date'])->toBe('2026-12-19');
});

it('crosses the new year: tomorrow, Friday, next week and the ISO week of New Year', function () {
    // Четвер 31.12.2026 23:30 за Києвом — це ще 2026 рік, хоча в UTC 21:30.
    $now = kyiv('2026-12-31 23:30');
    $rows = resolver()->calendar($now, 14);

    expect(resolver()->relativeDay($now, 1))->toBe('2027-01-01')
        ->and(resolver()->relativeDay($now, 2))->toBe('2027-01-02')
        ->and(resolver()->nextWeekday($now, 5))->toBe('2027-01-01')
        // ISO-тиждень 53 2026 року: пн 28.12.2026 — нд 03.01.2027; наступний — 04–10.01.2027.
        ->and(resolver()->thisWeek($now))->toBe(['2026-12-28', '2027-01-03'])
        ->and(resolver()->nextWeek($now))->toBe(['2027-01-04', '2027-01-10'])
        ->and($rows[3])->toBe(['date' => '2027-01-03', 'weekday' => 7, 'labels' => ['this_week']])
        ->and($rows[4])->toBe(['date' => '2027-01-04', 'weekday' => 1, 'labels' => ['next_week']])
        ->and(resolver()->at('2027-01-01', '10:00')->toIso8601String())->toBe('2027-01-01T08:00:00+00:00');

    // Та сама мить у UTC, але вже 1 січня за Києвом: «завтра» — 2 січня.
    $newYear = CarbonImmutable::parse('2026-12-31 22:30', 'UTC');

    expect(resolver()->relativeDay($newYear, 0))->toBe('2027-01-01')
        ->and(resolver()->relativeDay($newYear, 1))->toBe('2027-01-02');
});

it('keeps calendar days across the switch to summer time on 2027-03-28', function () {
    // Субота 27.03.2027 22:30: о 03:00 неділі годинник переводять на 04:00 (доба має 23 год).
    $now = kyiv('2027-03-27 22:30');
    $rows = resolver()->calendar($now, 3);

    expect(array_column($rows, 'date'))->toBe(['2027-03-27', '2027-03-28', '2027-03-29'])
        ->and(resolver()->relativeDay($now, 1))->toBe('2027-03-28')
        ->and(resolver()->relativeDay($now, 2))->toBe('2027-03-29')
        // До переходу UTC+2, після — UTC+3.
        ->and(resolver()->at('2027-03-27', '10:00')->toIso8601String())->toBe('2027-03-27T08:00:00+00:00')
        ->and(resolver()->at('2027-03-28', '10:00')->toIso8601String())->toBe('2027-03-28T07:00:00+00:00')
        // 03:30 у цю ніч не існує — береться 04:30 літнього часу.
        ->and(resolver()->at('2027-03-28', '03:30')->setTimezone(RDR_TZ)->format('H:i P'))->toBe('04:30 +03:00')
        ->and(resolver()->minutesOf(resolver()->at('2027-03-28', '15:00')))->toBe(15 * 60);

    // Опівночі після переходу «завтра» — понеділок, хоча до наступної півночі лише 23 год.
    $sunday = kyiv('2027-03-28 00:30');

    expect(resolver()->relativeDay($sunday, 1))->toBe('2027-03-29')
        ->and(resolver()->nextWeekday($sunday, 1))->toBe('2027-03-29');
});

it('keeps calendar days across the switch to winter time on 2027-10-31', function () {
    // Неділя 31.10.2027: о 04:00 годинник переводять на 03:00 (доба має 25 год).
    $now = kyiv('2027-10-30 23:50');

    expect(resolver()->relativeDay($now, 1))->toBe('2027-10-31')
        ->and(resolver()->relativeDay($now, 2))->toBe('2027-11-01')
        ->and(resolver()->at('2027-10-30', '10:00')->toIso8601String())->toBe('2027-10-30T07:00:00+00:00')
        ->and(resolver()->at('2027-10-31', '10:00')->toIso8601String())->toBe('2027-10-31T08:00:00+00:00')
        // 03:30 цієї ночі буває двічі — береться перше (літній час, +03:00).
        ->and(resolver()->at('2027-10-31', '03:30')->toIso8601String())->toBe('2027-10-31T00:30:00+00:00')
        ->and(resolver()->nextWeek($now))->toBe(['2027-11-01', '2027-11-07']);

    // Пізно ввечері 31.10 (уже зимовий час) «завтра» — понеділок 1.11, а не знову неділя.
    $late = kyiv('2027-10-31 23:30');

    expect(resolver()->relativeDay($late, 1))->toBe('2027-11-01')
        ->and(resolver()->calendar($late, 2)[1])->toBe(['date' => '2027-11-01', 'weekday' => 1, 'labels' => ['tomorrow', 'next_week']]);
});

it('computes the parts of the day from the working hours and the lunch break', function () {
    $work = [[9 * 60, 18 * 60]];
    $lunch = [[13 * 60, 14 * 60]];

    expect(resolver()->partOfDay('after_lunch', $work, $lunch))->toBe([14 * 60, 18 * 60])
        // Без перерви — від ai_settings.after_lunch_starts_at (13:00).
        ->and(resolver()->partOfDay('after_lunch', $work, []))->toBe([13 * 60, 18 * 60])
        ->and(resolver()->partOfDay('after_lunch', $work, [], '12:30'))->toBe([12 * 60 + 30, 18 * 60])
        ->and(resolver()->partOfDay('morning', $work, $lunch))->toBe([9 * 60, 12 * 60])
        ->and(resolver()->partOfDay('day', $work, $lunch))->toBe([12 * 60, 17 * 60])
        ->and(resolver()->partOfDay('evening', $work, $lunch))->toBe([17 * 60, 18 * 60])
        // Пізня зміна: ранку немає, вечір до кінця роботи.
        ->and(resolver()->partOfDay('morning', [[13 * 60, 21 * 60]], []))->toBeNull()
        ->and(resolver()->partOfDay('evening', [[13 * 60, 21 * 60]], []))->toBe([17 * 60, 21 * 60])
        ->and(resolver()->partOfDay('after_lunch', [], []))->toBeNull();
});

it('picks the hour within the working hours for «at six» and «at three»', function () {
    $work = [[9 * 60, 18 * 60]];

    expect(resolver()->hourOnClock(6, 0, $work))->toBe(['time' => '18:00', 'outside' => true])
        ->and(resolver()->hourOnClock(3, 0, $work))->toBe(['time' => '15:00', 'outside' => false])
        ->and(resolver()->hourOnClock(10, 30, $work))->toBe(['time' => '10:30', 'outside' => false])
        ->and(resolver()->hourOnClock(6, 0, [[6 * 60, 14 * 60]]))->toBe(['time' => '06:00', 'outside' => false])
        ->and(resolver()->hourOnClock(5, 0, [[9 * 60, 18 * 60]]))->toBe(['time' => '17:00', 'outside' => false])
        ->and(resolver()->hourOnClock(15, 0, $work))->toBe(['time' => '15:00', 'outside' => false])
        ->and(resolver()->hourOnClock(20, 0, $work))->toBe(['time' => '20:00', 'outside' => true]);
});

it('takes the screen date, today or the nearest working day when the date is not named', function () {
    $workingWeekdays = fn (string $date): bool => CarbonImmutable::parse($date)->dayOfWeekIso <= 5;

    // Неділя — вихідний: найближчий робочий день — понеділок.
    expect(resolver()->defaultDate(kyiv('2026-12-06 10:15'), null, '15:00', $workingWeekdays))->toBe('2026-12-07')
        ->and(resolver()->defaultDate(kyiv('2026-12-08 10:15'), null, '15:00', $workingWeekdays))->toBe('2026-12-08')
        // 09:00 у вівторок уже минула — середа.
        ->and(resolver()->defaultDate(kyiv('2026-12-08 10:15'), null, '09:00', $workingWeekdays))->toBe('2026-12-09')
        ->and(resolver()->defaultDate(kyiv('2026-12-08 10:15'), '2026-12-10', '09:00', $workingWeekdays))->toBe('2026-12-10')
        // П'ятниця 31.12.2027 ввечері — наступний робочий день у новому році.
        ->and(resolver()->defaultDate(kyiv('2027-12-31 19:00'), null, '10:00', $workingWeekdays))->toBe('2028-01-03');
});

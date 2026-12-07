<?php

use App\Modules\Scheduling\Availability\AvailabilityEngine;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Tenancy\Exceptions\MissingTenantContext;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Support\Schema\Seed;

/*
 * AvailabilityEngine v0 (задача 1.1.5, арх. 6.2, 6.6) на справжній схемі під nails_app.
 *
 * Базові умови арх. 6.6: день 9:00–18:00, послуга 60 хв, без буферів, slot_step_minutes = NULL. Ущільнення у v0
 * немає (задача 1.2.4), тож очікування — як «з вимкненим ущільненням».
 * 2027-02-01 — понеділок, Київ узимку UTC+2.
 */

const AVAILABILITY_TZ = 'Europe/Kyiv';
const AVAILABILITY_MONDAY = '2027-02-01';

/**
 * @param  array<string, mixed>  $rules
 * @param  list<array{int, string, string, string}>|null  $intervals
 * @return array{tenant: string, staff: string, client: string}
 */
function availabilityFixture(array $rules = [], ?array $intervals = null, string $validFrom = '2027-01-01'): array
{
    $tenant = Seed::tenant();
    $staff = Seed::staff($tenant);
    Seed::bookingRules($tenant, $rules);
    Seed::weeklyTemplate($tenant, $staff, $validFrom, null, $intervals ?? array_map(
        fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
        [1, 2, 3, 4, 5],
    ));

    return ['tenant' => $tenant, 'staff' => $staff, 'client' => Seed::client($tenant)];
}

/**
 * Запис на локальний час Києва (тригер сам рахує occupied).
 *
 * @param  array<string, mixed>  $attributes
 */
function bookAt(array $f, string $localStart, int $minutes = 60, array $attributes = []): void
{
    $start = CarbonImmutable::parse($localStart, AVAILABILITY_TZ);

    Seed::db()->table('appointments')->insert(Seed::appointment(
        $f['tenant'],
        $f['staff'],
        $f['client'],
        $start->toIso8601String(),
        $start->addMinutes($minutes)->toIso8601String(),
        $attributes,
    ));
}

/**
 * @return list<DaySlots>
 */
function availability(string $tenant, string $staff, string $service, string $from, string $to, Audience $audience, string $nowLocal): array
{
    return app(TenantDb::class)->run($tenant, fn () => app(AvailabilityEngine::class)->slots(new AvailabilityQuery(
        staffId: $staff,
        serviceId: $service,
        from: $from,
        to: $to,
        audience: $audience,
        now: CarbonImmutable::parse($nowLocal, AVAILABILITY_TZ),
    )));
}

/**
 * Вікна по датах у локальному часі Києва: ['2027-02-01' => ['09:00', …]].
 *
 * @param  list<DaySlots>  $days
 * @return array<string, list<string>>
 */
function localTimes(array $days): array
{
    $result = [];

    foreach ($days as $day) {
        $result[$day->date] = array_map(fn (CarbonImmutable $t) => $t->setTimezone(AVAILABILITY_TZ)->format('H:i'), $day->starts());
    }

    return $result;
}

/**
 * @return list<string>
 */
function mondaySlots(array $f, string $service, Audience $audience = Audience::Client, string $nowLocal = '2027-01-31 12:00'): array
{
    return localTimes(availability($f['tenant'], $f['staff'], $service, AVAILABILITY_MONDAY, AVAILABILITY_MONDAY, $audience, $nowLocal))[AVAILABILITY_MONDAY] ?? [];
}

describe('cases of arch 6.6', function () {
    it('offers the whole grid of an empty day', function () {
        $f = availabilityFixture();

        expect(mondaySlots($f, Seed::service($f['tenant'])))
            ->toBe(['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00']);
    });

    it('returns 12, 13, 14, 16, 17 for case 6 (client bookings at 9-11, staff booking at 15, compaction off)', function () {
        $f = availabilityFixture();
        bookAt($f, AVAILABILITY_MONDAY.' 09:00');
        bookAt($f, AVAILABILITY_MONDAY.' 10:00');
        bookAt($f, AVAILABILITY_MONDAY.' 11:00');
        bookAt($f, AVAILABILITY_MONDAY.' 15:00', 60, ['source' => 'staff_app', 'created_by_type' => 'staff']);
        $service = Seed::service($f['tenant']);

        expect(mondaySlots($f, $service))->toBe(['12:00', '13:00', '14:00', '16:00', '17:00'])
            ->and(mondaySlots($f, $service, Audience::Staff))->toBe(['12:00', '13:00', '14:00', '16:00', '17:00']);
    });

    it('steps by duration plus buffer for a 90-minute service with ba = 15', function () {
        $f = availabilityFixture();

        expect(mondaySlots($f, Seed::service($f['tenant'], 90, ['buffer_after_min' => 15])))
            ->toBe(['09:00', '10:45', '12:30', '14:15', '16:00']);
    });

    it('takes buffers from the booking rules when the service has none', function () {
        $f = availabilityFixture(['default_buffer_after_min' => 15]);

        expect(mondaySlots($f, Seed::service($f['tenant'], 90)))->toBe(['09:00', '10:45', '12:30', '14:15', '16:00']);
    });

    it('applies the minimum lead time for clients only', function () {
        $f = availabilityFixture(['min_lead_minutes' => 120]);
        $service = Seed::service($f['tenant']);

        // now = 10:20 того самого дня, min_lead 120 хв → не раніше 12:20.
        expect(mondaySlots($f, $service, Audience::Client, AVAILABILITY_MONDAY.' 10:20'))->toBe(['13:00', '14:00', '15:00', '16:00', '17:00'])
            ->and(mondaySlots($f, $service, Audience::Staff, AVAILABILITY_MONDAY.' 10:20'))
            ->toBe(['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00']);
    });

    it('does not return dates beyond the horizon to clients', function () {
        $f = availabilityFixture(['horizon_days' => 3]);
        $service = Seed::service($f['tenant']);

        // Сьогодні неділя 31.01 → горизонт до середи 03.02 включно; дати до сьогодні клієнту теж не потрібні.
        $client = availability($f['tenant'], $f['staff'], $service, '2027-01-29', '2027-02-05', Audience::Client, '2027-01-31 12:00');
        $staff = availability($f['tenant'], $f['staff'], $service, '2027-01-29', '2027-02-05', Audience::Staff, '2027-01-31 12:00');

        expect(array_keys(localTimes($client)))->toBe(['2027-01-31', '2027-02-01', '2027-02-02', '2027-02-03'])
            ->and(localTimes($client)['2027-01-31'])->toBe([])
            ->and(localTimes($client)['2027-02-03'])->toHaveCount(9)
            ->and(array_keys(localTimes($staff)))->toHaveCount(8)
            ->and(localTimes($staff)['2027-02-05'])->toHaveCount(9);
    });

    it('counts the break as working minutes: break 13-14 and a booking at 12', function () {
        $f = availabilityFixture(intervals: [[1, '09:00', '18:00', 'work'], [1, '13:00', '14:00', 'break']]);
        bookAt($f, AVAILABILITY_MONDAY.' 12:00');

        expect(mondaySlots($f, Seed::service($f['tenant'])))->toBe(['09:00', '10:00', '11:00', '14:00', '15:00', '16:00', '17:00']);
    });
});

describe('occupancy, grid and tail', function () {
    it('restarts the grid after a booking that ends off the grid, honouring its own buffers', function () {
        $f = availabilityFixture();
        // Запис 12:00–13:00 з перервою після нього 15 хв займає 12:00–13:15.
        bookAt($f, AVAILABILITY_MONDAY.' 12:00', 60, ['buffer_after_min' => 15]);

        expect(mondaySlots($f, Seed::service($f['tenant'])))
            ->toBe(['09:00', '10:00', '11:00', '13:15', '14:15', '15:15', '16:15']);
    });

    it('adds a tail slot right before a booking that breaks the grid', function () {
        $f = availabilityFixture();
        bookAt($f, AVAILABILITY_MONDAY.' 10:30', 60, ['source' => 'staff_app', 'created_by_type' => 'staff']);

        expect(mondaySlots($f, Seed::service($f['tenant'])))
            ->toBe(['09:00', '09:30', '11:30', '12:30', '13:30', '14:30', '15:30', '16:30']);
    });

    it('keeps the buffers of the requested service clear of other bookings', function () {
        $f = availabilityFixture();
        bookAt($f, AVAILABILITY_MONDAY.' 12:00');

        // bb = 15: запис займає [t − 15, t + 60), крок 75 хв.
        expect(mondaySlots($f, Seed::service($f['tenant'], 60, ['buffer_before_min' => 15])))
            ->toBe(['09:00', '10:15', '11:00', '13:15', '14:30', '15:45', '17:00']);
    });

    it('lets the occupancy go beyond working hours but keeps the core inside them', function () {
        $f = availabilityFixture(intervals: [[1, '09:00', '12:00', 'work']]);

        // ba = 30 виходить за 12:00 — це дозволено (арх. 6.1), ядро 60 хв має закінчитися до 12:00.
        expect(mondaySlots($f, Seed::service($f['tenant'], 60, ['buffer_after_min' => 30])))->toBe(['09:00', '10:30']);
    });

    it('ignores inactive bookings and blocks on pending ones', function () {
        $f = availabilityFixture();
        bookAt($f, AVAILABILITY_MONDAY.' 09:00', 60, ['status' => 'cancelled', 'cancelled_at' => now()]);
        bookAt($f, AVAILABILITY_MONDAY.' 10:00', 60, ['status' => 'declined']);
        bookAt($f, AVAILABILITY_MONDAY.' 11:00', 60, ['status' => 'completed']);
        bookAt($f, AVAILABILITY_MONDAY.' 12:00', 60, ['status' => 'no_show']);
        bookAt($f, AVAILABILITY_MONDAY.' 13:00', 60, ['status' => 'pending']);

        expect(mondaySlots($f, Seed::service($f['tenant'])))
            ->toBe(['09:00', '10:00', '11:00', '12:00', '14:00', '15:00', '16:00', '17:00']);
    });

    it('takes buffers of a booking on the previous evening into account', function () {
        $f = availabilityFixture(intervals: [[7, '20:00', '23:00', 'work'], [1, '00:00', '03:00', 'work']]);
        // Запис у неділю 22:00–23:00 з перервою 90 хв займає до 00:30 понеділка.
        bookAt($f, '2027-01-31 22:00', 60, ['buffer_after_min' => 90]);

        expect(mondaySlots($f, Seed::service($f['tenant']), Audience::Staff))->toBe(['00:30', '01:30']);
    });

    it('uses the fixed slot step from the rules', function () {
        $f = availabilityFixture(['slot_step_minutes' => 30], [[1, '09:00', '12:00', 'work']]);

        expect(mondaySlots($f, Seed::service($f['tenant'])))->toBe(['09:00', '09:30', '10:00', '10:30', '11:00']);
    });

    it('returns only slots that the exclusion constraint accepts', function () {
        $f = availabilityFixture(intervals: [[1, '09:00', '13:00', 'work'], [1, '14:00', '18:00', 'work']]);
        bookAt($f, AVAILABILITY_MONDAY.' 09:40', 50, ['buffer_before_min' => 10, 'buffer_after_min' => 20]);
        bookAt($f, AVAILABILITY_MONDAY.' 15:05', 45, ['buffer_after_min' => 5]);
        $service = Seed::service($f['tenant'], 75, ['buffer_before_min' => 10, 'buffer_after_min' => 15]);

        $days = availability($f['tenant'], $f['staff'], $service, AVAILABILITY_MONDAY, AVAILABILITY_MONDAY, Audience::Staff, '2027-01-31 12:00');
        $starts = $days[0]->starts();
        $accepted = [];

        app(TenantDb::class)->run($f['tenant'], function (Connection $db) use ($f, $starts, &$accepted) {
            foreach ($starts as $start) {
                $db->beginTransaction();

                try {
                    $db->table('appointments')->insert(Seed::appointment(
                        $f['tenant'], $f['staff'], $f['client'],
                        $start->toIso8601String(), $start->addMinutes(75)->toIso8601String(),
                        ['buffer_before_min' => 10, 'buffer_after_min' => 15],
                    ));
                    $accepted[] = $start;
                } finally {
                    $db->rollBack();
                }
            }
        });

        expect($starts)->not->toBeEmpty()
            ->and($accepted)->toHaveCount(count($starts));
    });
});

describe('time zone', function () {
    it('converts local working hours to UTC across the DST switches of 2027', function () {
        $f = availabilityFixture(intervals: [[6, '09:00', '18:00', 'work'], [7, '09:00', '18:00', 'work']]);
        $service = Seed::service($f['tenant']);

        $utc = function (string $date) use ($f, $service): array {
            $days = availability($f['tenant'], $f['staff'], $service, $date, $date, Audience::Staff, '2027-01-01 12:00');

            $starts = $days[0]->starts();

            return [$starts[0]->toIso8601String(), $starts[count($starts) - 1]->toIso8601String(), count($starts)];
        };

        expect($utc('2027-03-27'))->toBe(['2027-03-27T07:00:00+00:00', '2027-03-27T15:00:00+00:00', 9])
            ->and($utc('2027-03-28'))->toBe(['2027-03-28T06:00:00+00:00', '2027-03-28T14:00:00+00:00', 9])
            ->and($utc('2027-10-30'))->toBe(['2027-10-30T06:00:00+00:00', '2027-10-30T14:00:00+00:00', 9])
            ->and($utc('2027-10-31'))->toBe(['2027-10-31T07:00:00+00:00', '2027-10-31T15:00:00+00:00', 9]);
    });

    it('uses the time zone of the tenant', function () {
        $f = availabilityFixture();
        Seed::db()->table('tenants')->where('id', $f['tenant'])->update(['timezone' => 'Europe/Warsaw']);

        $days = availability($f['tenant'], $f['staff'], Seed::service($f['tenant']), AVAILABILITY_MONDAY, AVAILABILITY_MONDAY, Audience::Staff, '2027-01-31 12:00');

        expect($days[0]->starts()[0]->toIso8601String())->toBe('2027-02-01T08:00:00+00:00');
    });
});

describe('schedule and eligibility', function () {
    it('switches between versions of the weekly template and gives no slots on days without one', function () {
        $f = availabilityFixture(validFrom: '2027-02-01');
        Seed::db()->table('schedule_templates')->where('staff_id', $f['staff'])->update(['valid_to' => '2027-02-02']);
        Seed::weeklyTemplate($f['tenant'], $f['staff'], '2027-02-03', null, [[3, '10:00', '12:00', 'work']]);

        $days = localTimes(availability($f['tenant'], $f['staff'], Seed::service($f['tenant']), '2027-01-29', '2027-02-04', Audience::Staff, '2027-01-01 12:00'));

        expect($days)->toBe([
            '2027-01-29' => [],
            '2027-01-30' => [],
            '2027-01-31' => [],
            '2027-02-01' => ['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00'],
            '2027-02-02' => ['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00'],
            '2027-02-03' => ['10:00', '11:00'],
            '2027-02-04' => [],
        ]);
    });

    it('returns nothing for services that cannot be booked', function (array $attributes, array $expectedForStaff) {
        $f = availabilityFixture(intervals: [[1, '09:00', '11:00', 'work']]);
        $service = Seed::service($f['tenant'], 60, $attributes);

        expect(mondaySlots($f, $service))->toBe([])
            ->and(mondaySlots($f, $service, Audience::Staff))->toBe($expectedForStaff);
    })->with([
        'inactive' => [['is_active' => false], []],
        'deleted' => [['deleted_at' => '2027-01-01 00:00:00+00'], []],
        'addon' => [['kind' => 'addon'], []],
        'not bookable online (the master still can)' => [['is_bookable_online' => false], ['09:00', '10:00']],
    ]);

    it('returns nothing to clients for staff that is not bookable, and to anyone for inactive staff', function () {
        $f = availabilityFixture(intervals: [[1, '09:00', '11:00', 'work']]);
        $service = Seed::service($f['tenant']);

        Seed::db()->table('staff')->where('id', $f['staff'])->update(['is_bookable' => false]);

        expect(mondaySlots($f, $service))->toBe([])
            ->and(mondaySlots($f, $service, Audience::Staff))->toBe(['09:00', '10:00']);

        Seed::db()->table('staff')->where('id', $f['staff'])->update(['is_active' => false]);

        expect(mondaySlots($f, $service, Audience::Staff))->toBe([]);
    });

    it('returns nothing for unknown staff or a service of another tenant', function () {
        $f = availabilityFixture();
        $other = Seed::tenant();
        $foreignService = Seed::service($other);

        expect(mondaySlots($f, $foreignService, Audience::Staff))->toBe([])
            ->and(availability($f['tenant'], (string) Str::uuid7(), Seed::service($f['tenant']), AVAILABILITY_MONDAY, AVAILABILITY_MONDAY, Audience::Staff, '2027-01-31 12:00'))->toBe([]);
    });
});

describe('contract', function () {
    it('requires a tenant context', function () {
        $f = availabilityFixture();

        expect(fn () => app(AvailabilityEngine::class)->slots(new AvailabilityQuery(
            $f['staff'], Seed::service($f['tenant']), AVAILABILITY_MONDAY, AVAILABILITY_MONDAY, Audience::Client, CarbonImmutable::now(),
        )))->toThrow(MissingTenantContext::class);
    });

    it('rejects malformed or too long date ranges', function (string $from, string $to) {
        $f = availabilityFixture();
        $service = Seed::service($f['tenant']);

        expect(fn () => availability($f['tenant'], $f['staff'], $service, $from, $to, Audience::Staff, '2027-01-31 12:00'))
            ->toThrow(InvalidArgumentException::class);
    })->with([
        'not a date' => ['2027-02-30', '2027-03-01'],
        'wrong format' => ['01.02.2027', '2027-02-02'],
        'reversed' => ['2027-02-02', '2027-02-01'],
        'more than 93 days' => ['2027-02-01', '2027-05-05'],
    ]);

    it('reports the service spec with each day', function () {
        $f = availabilityFixture(['default_buffer_before_min' => 5]);
        $days = availability($f['tenant'], $f['staff'], Seed::service($f['tenant'], 90, ['buffer_after_min' => 15, 'price_amount' => 65000]), AVAILABILITY_MONDAY, AVAILABILITY_MONDAY, Audience::Client, '2027-01-31 12:00');

        $spec = $days[0]->specs[$f['staff']];

        expect([$spec->durationMin, $spec->bufferBeforeMin, $spec->bufferAfterMin, $spec->priceAmount])->toBe([90, 5, 15, 65000])
            ->and(array_keys($days[0]->specs))->toBe([$f['staff']])
            ->and($spec->services)->toHaveCount(1);
    });
});

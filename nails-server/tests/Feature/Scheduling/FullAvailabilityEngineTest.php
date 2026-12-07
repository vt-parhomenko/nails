<?php

use App\Modules\Scheduling\Availability\AvailabilityEngine;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\Slot;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Schema\Seed;

/*
 * AvailabilityEngine — повна версія (задача 1.2.4, арх. 6.1–6.4, 6.6) на справжній схемі під nails_app: ущільнення
 * в робочих хвилинах і recommended, правила ущільнення дати (загальні й періоди), перенесення
 * (exclude_appointment_id), додаткові послуги й комбо, «будь-який майстер» з призначенням за арх. 6.4.
 *
 * Базові умови арх. 6.6: день 9:00–18:00, послуга 60 хв, без буферів, вікна впритул, ущільнення увімкнено, N = 3.
 * 2027-02-01 — понеділок, Київ узимку UTC+2; «зараз» — неділя 31.01 12:00.
 * Тести через публічний API (запис клієнтом, приклад ТЗ) — tests/Feature/PublicApi/CompactionTest.php.
 */

const FULL_TZ = 'Europe/Kyiv';
const FULL_MONDAY = '2027-02-01';
const FULL_NOW = '2027-01-31 12:00';

/**
 * @param  array<string, mixed>  $rules
 * @return array{tenant: string, staff: string, client: string, service: string}
 */
function fullFixture(array $rules = [], ?array $intervals = null): array
{
    $tenant = Seed::tenant(['mode' => 'studio']);
    $staff = Seed::staff($tenant, null, ['display_name' => 'Анна', 'position' => 1]);
    Seed::bookingRules($tenant, array_merge(['compaction_enabled' => true, 'compaction_slots' => 3, 'allow_any_staff' => true], $rules));
    fullTemplate($tenant, $staff, $intervals);

    return ['tenant' => $tenant, 'staff' => $staff, 'client' => Seed::client($tenant), 'service' => Seed::service($tenant)];
}

/**
 * @param  list<array{int, string, string, string}>|null  $intervals
 */
function fullTemplate(string $tenant, string $staff, ?array $intervals = null): void
{
    Seed::weeklyTemplate($tenant, $staff, '2027-01-01', null, $intervals ?? array_map(
        fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
        [1, 2, 3, 4, 5],
    ));
}

/**
 * Період правил запису: лише задані поля, решта (NULL) — «як у загальних».
 *
 * @param  array<string, mixed>  $rules
 */
function fullPeriod(array $f, string $from, ?string $to, array $rules): void
{
    Seed::db()->table('booking_rules')->insert(array_merge([
        'id' => (string) Str::uuid7(), 'tenant_id' => $f['tenant'], 'date_from' => $from, 'date_to' => $to,
    ], $rules));
}

/**
 * Запис на локальний час Києва; повертає id.
 *
 * @param  array<string, mixed>  $attributes
 */
function fullBook(array $f, string $localStart, int $minutes = 60, array $attributes = [], ?string $staff = null): string
{
    $start = CarbonImmutable::parse($localStart, FULL_TZ);
    $row = Seed::appointment($f['tenant'], $staff ?? $f['staff'], $f['client'], $start->toIso8601String(), $start->addMinutes($minutes)->toIso8601String(), $attributes);
    Seed::db()->table('appointments')->insert($row);

    return $row['id'];
}

/**
 * @param  list<string>  $addons
 * @return list<DaySlots>
 */
function fullDays(array $f, Audience $audience = Audience::Client, string $from = FULL_MONDAY, ?string $to = null, ?string $service = null, array $addons = [], ?string $exclude = null, string|false|null $staff = null, string $now = FULL_NOW): array
{
    return app(TenantDb::class)->run($f['tenant'], fn () => app(AvailabilityEngine::class)->slots(new AvailabilityQuery(
        staffId: $staff === false ? null : ($staff ?? $f['staff']),
        serviceId: $service ?? $f['service'],
        from: $from,
        to: $to ?? $from,
        audience: $audience,
        now: CarbonImmutable::parse($now, FULL_TZ),
        addonIds: $addons,
        excludeAppointmentId: $exclude,
    )));
}

/**
 * Вікна дня в локальному часі: ['09:00', …].
 *
 * @return list<string>
 */
function fullTimes(?DaySlots $day): array
{
    return $day === null ? [] : array_map(fn (Slot $s) => $s->start->setTimezone(FULL_TZ)->format('H:i'), $day->slots);
}

/**
 * Вікна з прапорцем recommended: ['09:00' => true, …].
 *
 * @return array<string, bool>
 */
function fullRecommended(DaySlots $day): array
{
    $result = [];

    foreach ($day->slots as $slot) {
        $result[$slot->start->setTimezone(FULL_TZ)->format('H:i')] = $slot->recommended();
    }

    return $result;
}

describe('compaction in working minutes', function () {
    it('gives the client the windows nearest to the bookings and marks them recommended for the master (cases 5 and 7)', function () {
        $f = fullFixture();
        foreach (['09:00', '10:00', '11:00'] as $time) {
            fullBook($f, FULL_MONDAY." {$time}");
        }
        fullBook($f, FULL_MONDAY.' 15:00', 60, ['source' => 'staff_app', 'created_by_type' => 'staff']);

        expect(fullTimes(fullDays($f)[0]))->toBe(['12:00', '14:00', '16:00'])
            ->and(fullRecommended(fullDays($f, Audience::Staff)[0]))->toBe([
                '12:00' => true, '13:00' => false, '14:00' => true, '16:00' => true, '17:00' => false,
            ]);
    });

    it('treats a window right after the lunch break as adjacent to a booking before it', function () {
        $f = fullFixture(intervals: [[1, '09:00', '18:00', 'work'], [1, '13:00', '14:00', 'break']]);
        fullBook($f, FULL_MONDAY.' 12:00');

        expect(fullTimes(fullDays($f)[0]))->toBe(['10:00', '11:00', '14:00']);
    });

    it('compacts after the minimum lead time: 13, 14, 15 for now = 10:20 and 120 minutes', function () {
        $f = fullFixture(['min_lead_minutes' => 120]);

        expect(fullTimes(fullDays($f, now: FULL_MONDAY.' 10:20')[0]))->toBe(['13:00', '14:00', '15:00'])
            // Майстру — уся сітка; recommended — лише те, що бачить клієнт.
            ->and(array_keys(array_filter(fullRecommended(fullDays($f, Audience::Staff, now: FULL_MONDAY.' 10:20')[0]))))->toBe(['13:00', '14:00', '15:00']);
    });

    it('measures the gap with the buffers of the service and of the bookings', function () {
        $f = fullFixture(['default_buffer_after_min' => 15]);
        // Запис 11:00–12:00 з перервою 15 хв займає до 12:15.
        fullBook($f, FULL_MONDAY.' 11:00', 60, ['buffer_after_min' => 15]);

        // Крок 75 хв (60 + ba 15): 09:00, хвіст 09:45 (його ba закінчується саме об 11:00), 12:15, 13:30, 14:45, 16:00.
        // gap: 09:45 і 12:15 — 0 (впритул з буферами), 09:00 — 45, 13:30 — 75.
        expect(fullTimes(fullDays($f)[0]))->toBe(['09:00', '09:45', '12:15']);
    });

    it('lets the master see everything: compaction, lead time and horizon do not apply to STAFF', function () {
        $f = fullFixture(['horizon_days' => 1, 'min_lead_minutes' => 600]);

        // Понеділок — у межах горизонту (сьогодні неділя): клієнт бачить три вікна після мінімального часу (з 22:00 неділі).
        $friday = fullDays($f, Audience::Staff, '2027-02-05')[0];

        expect(fullTimes(fullDays($f)[0]))->toBe(['09:00', '10:00', '11:00'])
            ->and(fullTimes($friday))->toHaveCount(9)
            // П'ятниця за горизонтом клієнта: вікна є, але клієнти їх не бачать.
            ->and(array_filter(fullRecommended($friday)))->toBe([])
            ->and(fullDays($f, from: '2027-02-05'))->toBe([]);
    });
});

describe('compaction settings: general and for date periods', function () {
    it('takes the switch and N from the rules of each date', function () {
        $f = fullFixture(['compaction_slots' => 2]);
        // Вт–ср — період без ущільнення, чт — період з N = 4, пт — загальні правила (N = 2).
        fullPeriod($f, '2027-02-02', '2027-02-03', ['compaction_enabled' => false]);
        fullPeriod($f, '2027-02-04', '2027-02-04', ['compaction_slots' => 4]);

        $days = fullDays($f, from: FULL_MONDAY, to: '2027-02-05');

        expect(array_map(fn (DaySlots $d) => count($d->slots), $days))->toBe([2, 9, 9, 4, 2]);
    });

    it('turns compaction off in the general rules and back on for a period', function () {
        $f = fullFixture(['compaction_enabled' => false]);
        fullPeriod($f, '2027-02-02', null, ['compaction_enabled' => true]);

        $days = fullDays($f, from: FULL_MONDAY, to: '2027-02-02');

        expect(fullTimes($days[0]))->toHaveCount(9)
            ->and(fullTimes($days[1]))->toBe(['09:00', '10:00', '11:00']);
    });
});

describe('rescheduling: exclude_appointment_id', function () {
    it('does not count the booking being moved: own 12:00 + another 09:00 → 10, 11, 12', function () {
        $f = fullFixture();
        $own = fullBook($f, FULL_MONDAY.' 12:00');
        fullBook($f, FULL_MONDAY.' 09:00');

        expect(fullTimes(fullDays($f, exclude: $own)[0]))->toBe(['10:00', '11:00', '12:00'])
            // Без виключення: 10, 11, 13 — і вибір 13:00 лишив би діру 10–13.
            ->and(fullTimes(fullDays($f)[0]))->toBe(['10:00', '11:00', '13:00']);
    });

    it('treats the day with only the own booking as empty: 09, 10, 11', function () {
        $f = fullFixture();
        $own = fullBook($f, FULL_MONDAY.' 12:00');

        expect(fullTimes(fullDays($f, exclude: $own)[0]))->toBe(['09:00', '10:00', '11:00']);
    });
});

describe('addons and combos', function () {
    it('adds the duration and price of the addons, as the master performs them', function () {
        $f = fullFixture(['compaction_enabled' => false]);
        $design = Seed::addon($f['tenant'], [$f['service']], 30, ['price_amount' => 20000]);
        $removal = Seed::addon($f['tenant'], [$f['service']], 15, ['price_amount' => 10000]);
        Seed::staffService($f['tenant'], $f['staff'], $design, 45, 25000);

        $day = fullDays($f, addons: [$removal, $design])[0];
        $spec = $day->specs[$f['staff']];

        // 60 + 45 (перевизначення майстра) + 15 = 120 хв; 500 + 250 + 100 ₴; позиції — у порядку service_addons.
        expect([$spec->durationMin, $spec->priceAmount])->toBe([120, 85000])
            ->and(array_map(fn ($s) => $s->id, $spec->services))->toBe([$f['service'], $design, $removal])
            ->and(fullTimes($day))->toBe(['09:00', '11:00', '13:00', '15:00']);
    });

    it('gives nothing for an addon that does not belong to the service', function () {
        $f = fullFixture();
        $other = Seed::service($f['tenant']);
        $foreignAddon = Seed::addon($f['tenant'], [$other]);

        expect(fullDays($f, addons: [$foreignAddon]))->toBe([])
            ->and(fullDays($f, Audience::Staff, addons: [$f['service']]))->toBe([]);
    });

    it('fits the whole combo into the window: combo of 120 minutes and a booking at 10 → 11, 13, 15', function () {
        $f = fullFixture();
        $pedicure = Seed::service($f['tenant'], 60, ['name' => 'Педикюр']);
        $combo = Seed::combo($f['tenant'], [$f['service'], $pedicure], 120);
        fullBook($f, FULL_MONDAY.' 10:00');

        $day = fullDays($f, service: $combo)[0];

        expect(fullTimes($day))->toBe(['11:00', '13:00', '15:00'])
            ->and($day->specs[$f['staff']]->durationMin)->toBe(120)
            ->and($day->specs[$f['staff']]->priceAmount)->toBe(90000);
    });

    it('does not offer a combo to a master who does not perform one of its items', function () {
        $f = fullFixture();
        $pedicure = Seed::service($f['tenant'], 60, ['name' => 'Педикюр']);
        $combo = Seed::combo($f['tenant'], [$f['service'], $pedicure]);
        Seed::staffService($f['tenant'], $f['staff'], $pedicure, isEnabled: false);

        expect(fullDays($f, service: $combo))->toBe([])
            ->and(fullDays($f))->not->toBe([]);
    });
});

describe('any staff member', function () {
    it('merges the compacted windows of every master and orders the masters by gap, load and position', function () {
        $f = fullFixture();
        $bohdana = Seed::staff($f['tenant'], null, ['display_name' => 'Богдана', 'position' => 2]);
        fullTemplate($f['tenant'], $bohdana);
        // Анна: 10:00–11:00. Богдана: 12:00–13:00 і 14:00–16:00 (більше заброньованих хвилин).
        fullBook($f, FULL_MONDAY.' 10:00');
        fullBook($f, FULL_MONDAY.' 12:00', staff: $bohdana);
        fullBook($f, FULL_MONDAY.' 14:00', 120, staff: $bohdana);

        $day = fullDays($f, staff: false)[0];
        $staffAt = [];
        foreach ($day->slots as $slot) {
            $staffAt[$slot->start->setTimezone(FULL_TZ)->format('H:i')] = $slot->staffIds();
        }

        // Ущільнення в кожного своє: Анна — 09, 11, 12; Богдана — 11, 13, 16. 11:00 обидві мають gap 0 →
        // менше навантаження в Анни (60 хв проти 180).
        expect($staffAt)->toBe([
            '09:00' => [$f['staff']],
            '11:00' => [$f['staff'], $bohdana],
            '12:00' => [$f['staff']],
            '13:00' => [$bohdana],
            '16:00' => [$bohdana],
        ])->and(array_keys($day->specs))->toBe([$f['staff'], $bohdana]);
    });

    it('prefers the master who already works that day, then the position for two empty days', function () {
        $f = fullFixture();
        $bohdana = Seed::staff($f['tenant'], null, ['display_name' => 'Богдана', 'position' => 0]);
        fullTemplate($f['tenant'], $bohdana);

        // Обидві вільні: першою — Богдана (position 0).
        expect(fullDays($f, staff: false)[0]->slots[0]->staffIds())->toBe([$bohdana, $f['staff']]);

        fullBook($f, FULL_MONDAY.' 12:00');
        $day = fullDays($f, staff: false)[0];
        $at = fn (string $time) => $day->slotAt(CarbonImmutable::parse(FULL_MONDAY." {$time}", FULL_TZ))?->staffIds();

        // Анна після запису 12:00 бачить 10, 11, 13 (ущільнення), Богдана з порожнім днем — 09, 10, 11.
        // 10:00 і 11:00 є в обох: Анна вже працює того дня (gap 60 і 0), у Богдани gap невідомий → Анна першою,
        // хоча в Богдани менша position.
        expect($at('09:00'))->toBe([$bohdana])
            ->and($at('10:00'))->toBe([$f['staff'], $bohdana])
            ->and($at('11:00'))->toBe([$f['staff'], $bohdana])
            ->and($at('13:00'))->toBe([$f['staff']]);
    });

    it('skips masters who do not perform the selection or do not take online bookings', function () {
        $f = fullFixture();
        $bohdana = Seed::staff($f['tenant'], null, ['display_name' => 'Богдана', 'position' => 2]);
        $offline = Seed::staff($f['tenant'], null, ['display_name' => 'Віра', 'position' => 3, 'is_bookable' => false]);
        fullTemplate($f['tenant'], $bohdana);
        fullTemplate($f['tenant'], $offline);
        Seed::staffService($f['tenant'], $bohdana, $f['service'], isEnabled: false);

        expect(array_keys(fullDays($f, staff: false)[0]->specs))->toBe([$f['staff']])
            // Майстру (STAFF) підходить і той, хто не приймає онлайн-запис.
            ->and(array_keys(fullDays($f, Audience::Staff, staff: false)[0]->specs))->toBe([$f['staff'], $offline]);
    });

    it('gives clients any-staff windows only on dates where the rules allow it', function () {
        $f = fullFixture();
        fullPeriod($f, '2027-02-02', '2027-02-02', ['allow_any_staff' => false]);

        $days = fullDays($f, from: FULL_MONDAY, to: '2027-02-02', staff: false);

        expect(fullTimes($days[0]))->toBe(['09:00', '10:00', '11:00'])
            ->and(fullTimes($days[1]))->toBe([])
            // Обраний майстер і майстер (STAFF) прапорцем не обмежені.
            ->and(fullTimes(fullDays($f, from: '2027-02-02')[0]))->toBe(['09:00', '10:00', '11:00'])
            ->and(fullTimes(fullDays($f, Audience::Staff, '2027-02-02', staff: false)[0]))->toHaveCount(9);
    });
});

<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/v1/calendar/slots (задача 1.4.13, арх. 7.24): сітка слотів дня для застосунку майстра — вільні слоти
 * кожного майстра з кроком сітки й станом «відкритий для клієнтів» або причиною, чому ще ні. Джерело — той самий
 * рушій вікон, що й для сторінки запису, тож відкриті слоти дорівнюють публічному availability/slots.
 *
 * Студія: власниця Олена (position 0) і майстриня Марія (position 1), обидві пн–пт 09:00–18:00 з перервою 13–14;
 * послуга «Манікюр» 60 хв з онлайн-записом; ущільнення N = 3, мінімальний час 120 хв, горизонт 60 днів, крок —
 * впритул; опублікований текст згоди. «Зараз» — понеділок 07.12.2026 08:00 за Києвом.
 */

const GRID_TZ = 'Europe/Kyiv';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->slug = 'grid-'.Str::lower(Str::random(8));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => $this->slug]);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['position' => 1]);
    $this->rules = Seed::bookingRules($this->tenant, ['compaction_enabled' => true, 'compaction_slots' => 3, 'min_lead_minutes' => 120]);
    foreach ([$this->owner['staff'], $this->master['staff']] as $staff) {
        gridTemplate($this->tenant, $staff);
    }
    $this->service = Seed::service($this->tenant, 60, ['name' => 'Манікюр', 'position' => 0]);
    PublicApi::consent();
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function gridTemplate(string $tenant, string $staff): void
{
    $intervals = [];
    foreach (range(1, 5) as $weekday) {
        $intervals[] = [$weekday, '09:00', '18:00', 'work'];
        $intervals[] = [$weekday, '13:00', '14:00', 'break'];
    }
    Seed::weeklyTemplate($tenant, $staff, '2026-12-01', null, $intervals);
}

/**
 * @param  array<string, mixed>  $query
 */
function gridSlots(object $test, array $query = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->ownerToken)->getJson('/api/v1/calendar/slots?'.http_build_query(array_merge(
        ['from' => '2026-12-08', 'to' => '2026-12-08'],
        $query,
    )));
}

/**
 * Слоти дня майстра: 'HH:MM' → [offered, not_offered_reason].
 *
 * @return array<string, array{bool, string|null}>
 */
function gridDay(TestResponse $response, string $staffId, string $date): array
{
    $result = [];

    foreach (gridStaff($response, $staffId)['days'] as $day) {
        if ($day['date'] !== $date) {
            continue;
        }

        foreach ($day['slots'] as $slot) {
            $result[CarbonImmutable::parse($slot['start'])->setTimezone(GRID_TZ)->format('H:i')] = [$slot['offered'], $slot['not_offered_reason']];
        }
    }

    return $result;
}

/**
 * @return array<string, mixed>
 */
function gridStaff(TestResponse $response, string $staffId): array
{
    foreach ($response->json('data.staff') as $staff) {
        if ($staff['staff_id'] === $staffId) {
            return $staff;
        }
    }

    throw new RuntimeException("No grid for staff {$staffId}.");
}

function gridBook(object $test, string $staffId, string $localStart, int $minutes = 60): void
{
    $start = CarbonImmutable::parse($localStart, GRID_TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment(
        $test->tenant, $staffId, Seed::client($test->tenant), $start->toIso8601String(), $start->addMinutes($minutes)->toIso8601String(), ['total_duration_min' => $minutes],
    ));
}

/**
 * Відкриті слоти сітки й вікна публічного availability/slots для кожного майстра й кожної дати мають збігатися.
 *
 * @param  array<string, mixed>  $query  параметри сітки (service, addons)
 * @return array{offered: int, closed: int} скільки слотів відкрито й ні (щоб порівняння не було порожнім)
 */
function assertGridMatchesBookingPage(object $test, string $from, string $to, array $query = []): array
{
    $grid = gridSlots($test, array_merge(['from' => $from, 'to' => $to], $query))->assertOk();
    $counts = ['offered' => 0, 'closed' => 0];

    foreach ($grid->json('data.staff') as $staff) {
        foreach ($staff['days'] as $day) {
            $offered = array_values(array_map(
                static fn (array $slot): string => $slot['start'],
                array_filter($day['slots'], static fn (array $slot): bool => $slot['offered']),
            ));
            $counts['offered'] += count($offered);
            $counts['closed'] += count($day['slots']) - count($offered);

            $public = $test->getJson("/api/public/v1/{$test->slug}/availability/slots?".http_build_query(array_filter([
                'service' => $staff['service']['id'],
                'addons' => $query['addons'] ?? null,
                'staff' => $staff['staff_id'],
                'date' => $day['date'],
            ])));
            // Майстер без онлайн-запису чи послуга без нього: сторінка відповідає 422 — тобто нічого не пропонує.
            $windows = $public->status() === 422 ? [] : array_column($public->assertOk()->json('data.slots'), 'start');

            expect($offered)->toBe($windows, "{$staff['staff_id']} on {$day['date']}");

            // Кінець відкритого слота — той самий, що в публічному вікні.
            foreach (array_filter($day['slots'], static fn (array $slot): bool => $slot['offered']) as $slot) {
                expect(collect($public->json('data.slots'))->firstWhere('start', $slot['start'])['end'] ?? null)->toBe($slot['end']);
            }
        }
    }

    return $counts;
}

it('gives every free slot of the own days with the reason the clients are not offered it', function () {
    Seed::db()->table('booking_rules')->where('id', $this->rules)->update(['horizon_days' => 1]);
    gridBook($this, $this->owner['staff'], '2026-12-08 10:00');

    $response = gridSlots($this, ['from' => '2026-12-07', 'to' => '2026-12-09', 'staff' => $this->owner['staff']])->assertOk()
        ->assertJsonPath('data.from', '2026-12-07')
        ->assertJsonPath('data.to', '2026-12-09')
        ->assertJsonPath('data.timezone', GRID_TZ)
        ->assertJsonPath('data.calendar_version', 0)
        ->assertJsonPath('data.as_of', '2026-12-07T08:00:00+02:00')
        ->assertJsonPath('data.service_id', null)
        ->assertJsonPath('data.addon_ids', [])
        ->assertJsonCount(1, 'data.staff')
        ->assertJsonPath('data.staff.0.staff_id', $this->owner['staff'])
        ->assertJsonPath('data.staff.0.online_booking', 'enabled')
        ->assertJsonPath('data.staff.0.service', ['id' => $this->service, 'name' => 'Манікюр', 'duration_min' => 60])
        ->assertJsonPath('data.staff.0.days.0.date', '2026-12-07')
        ->assertJsonPath('data.staff.0.days.0.slot_step_min', 60)
        ->assertJsonPath('data.staff.0.days.1.slots.0', [
            'start' => '2026-12-08T09:00:00+02:00', 'end' => '2026-12-08T10:00:00+02:00', 'offered' => true, 'not_offered_reason' => null,
        ]);
    $own = $this->owner['staff'];

    // Сьогодні 08:00, мінімальний час 2 год: 09:00 рано, порожній день — перші три після нього.
    expect(gridDay($response, $own, '2026-12-07'))->toBe([
        '09:00' => [false, 'min_lead'], '10:00' => [true, null], '11:00' => [true, null], '12:00' => [true, null],
        '14:00' => [false, 'compaction'], '15:00' => [false, 'compaction'], '16:00' => [false, 'compaction'], '17:00' => [false, 'compaction'],
    ])
        // Запис 10–11: клієнтам — три найближчі до нього (перерва 13–14 не має слотів).
        ->and(gridDay($response, $own, '2026-12-08'))->toBe([
            '09:00' => [true, null], '11:00' => [true, null], '12:00' => [true, null],
            '14:00' => [false, 'compaction'], '15:00' => [false, 'compaction'], '16:00' => [false, 'compaction'], '17:00' => [false, 'compaction'],
        ])
        // Горизонт — 1 день: середа ще не відкрита, хоч майстер може записати будь-куди.
        ->and(array_values(array_unique(array_map(fn (array $s) => $s[1], gridDay($response, $own, '2026-12-09')))))->toBe(['beyond_horizon'])
        ->and(gridDay($response, $own, '2026-12-09'))->toHaveCount(8);
});

it('marks the slots whose start has passed as past', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:30:20', GRID_TZ));
    Seed::db()->table('booking_rules')->where('id', $this->rules)->update(['min_lead_minutes' => 60]);

    $response = gridSlots($this, ['from' => '2026-12-07', 'to' => '2026-12-07', 'staff' => $this->owner['staff']])->assertOk()
        // «Зараз» округлено вгору до хвилини — як у кешу вікон сторінки запису.
        ->assertJsonPath('data.as_of', '2026-12-07T10:31:00+02:00');

    expect(gridDay($response, $this->owner['staff'], '2026-12-07'))->toBe([
        '09:00' => [false, 'past'], '10:00' => [false, 'past'], '11:00' => [false, 'min_lead'], '12:00' => [true, null],
        '14:00' => [true, null], '15:00' => [true, null], '16:00' => [false, 'compaction'], '17:00' => [false, 'compaction'],
    ]);
});

it('offers exactly the times the booking page offers for the same master and service', function (Closure $arrange, array $query) {
    // Записи: вт 10:00 (Олена), ср 10:15–11:15 поза сіткою (Олена), чт 15:00–16:30 (Марія), пт 09:00 (обидві).
    gridBook($this, $this->owner['staff'], '2026-12-08 10:00');
    gridBook($this, $this->owner['staff'], '2026-12-09 10:15');
    gridBook($this, $this->master['staff'], '2026-12-10 15:00', 90);
    gridBook($this, $this->owner['staff'], '2026-12-11 09:00');
    gridBook($this, $this->master['staff'], '2026-12-11 09:00');
    $arrange($this);
    // {name} у параметрах — id, створений в arrange.
    $resolve = fn (mixed $value): mixed => is_string($value) && str_starts_with($value, '{') ? $this->{trim($value, '{}')} : $value;
    $query = array_map(fn (mixed $value): mixed => is_array($value) ? array_map($resolve, $value) : $resolve($value), $query);

    $counts = assertGridMatchesBookingPage($this, '2026-12-07', '2026-12-11', $query);

    expect($counts['offered'])->toBeGreaterThan(0)->and($counts['closed'])->toBeGreaterThan(0);
})->with([
    'compaction, lead time, a break and appointments' => [fn () => null, []],
    'compaction off' => [function (object $test) {
        Seed::db()->table('booking_rules')->where('id', $test->rules)->update(['compaction_enabled' => false]);
    }, []],
    'fixed step of 30 minutes and a buffer after the service' => [function (object $test) {
        Seed::db()->table('booking_rules')->where('id', $test->rules)->update(['slot_step_minutes' => 30]);
        Seed::db()->table('services')->where('id', $test->service)->update(['buffer_after_min' => 15]);
    }, []],
    'in the middle of the day: past slots and the lead time' => [function () {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 12:10:30', GRID_TZ));
    }, []],
    'a horizon of two days' => [function (object $test) {
        Seed::db()->table('booking_rules')->where('id', $test->rules)->update(['horizon_days' => 2]);
    }, []],
    'a period with other rules on Wednesday' => [function (object $test) {
        Seed::db()->table('booking_rules')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $test->tenant, 'date_from' => '2026-12-09', 'date_to' => '2026-12-09',
            'compaction_slots' => 1, 'slot_step_minutes' => 45, 'min_lead_minutes' => 0,
        ]);
    }, []],
    'a longer service with an addon from the request' => [function (object $test) {
        $test->pedicure = Seed::service($test->tenant, 90, ['name' => 'Педикюр', 'position' => 1]);
        $test->design = Seed::addon($test->tenant, [$test->pedicure], 30);
    }, ['service' => '{pedicure}', 'addons' => ['{design}']]],
    'a master without online booking' => [function (object $test) {
        Seed::db()->table('staff')->where('id', $test->master['staff'])->update(['is_bookable' => false]);
    }, []],
    'a master with an own duration' => [function (object $test) {
        Seed::staffService($test->tenant, $test->master['staff'], $test->service, 75);
    }, []],
]);

it('takes the shortest service each master performs with online booking when no service is asked for', function () {
    $express = Seed::service($this->tenant, 45, ['name' => 'Експрес-манікюр', 'position' => 1]);
    Seed::service($this->tenant, 30, ['name' => 'Зняття покриття', 'position' => 2, 'is_bookable_online' => false]);
    $pedicure = Seed::service($this->tenant, 90, ['name' => 'Педикюр', 'position' => 3]);
    // Марія не робить експрес-манікюр, а манікюр у неї — 50 хв.
    Seed::staffService($this->tenant, $this->master['staff'], $express, isEnabled: false);
    Seed::staffService($this->tenant, $this->master['staff'], $this->service, 50);
    // Ірина виконує лише зняття покриття — без онлайн-запису.
    $ira = Seed::staff($this->tenant, null, ['display_name' => 'Ірина', 'position' => 2]);
    gridTemplate($this->tenant, $ira);
    foreach ([$this->service, $express, $pedicure] as $service) {
        Seed::staffService($this->tenant, $ira, $service, isEnabled: false);
    }

    $response = gridSlots($this)->assertOk()
        ->assertJsonPath('data.service_id', null)
        ->assertJsonPath('data.staff.*.staff_id', [$this->owner['staff'], $this->master['staff'], $ira]);

    // Найкоротша з онлайн-записом: зняття (30 хв) без онлайн-запису не рахується; крок «впритул» — за нею.
    expect(gridStaff($response, $this->owner['staff']))->toMatchArray([
        'online_booking' => 'enabled',
        'service' => ['id' => $express, 'name' => 'Експрес-манікюр', 'duration_min' => 45],
    ])->and(gridStaff($response, $this->owner['staff'])['days'][0]['slot_step_min'])->toBe(45)
        ->and(gridStaff($response, $this->master['staff'])['service'])->toBe(['id' => $this->service, 'name' => 'Манікюр', 'duration_min' => 50])
        ->and(gridStaff($response, $this->master['staff'])['days'][0]['slot_step_min'])->toBe(50)
        // Немає жодної з онлайн-записом — найкоротша з решти, але жоден слот не відкритий.
        ->and(gridStaff($response, $ira))->toMatchArray([
            'online_booking' => 'service_not_online',
            'service' => ['id' => Seed::db()->table('services')->where('name', 'Зняття покриття')->value('id'), 'name' => 'Зняття покриття', 'duration_min' => 30],
        ])
        ->and(array_unique(array_column(gridStaff($response, $ira)['days'][0]['slots'], 'not_offered_reason')))->toBe(['online_booking_off'])
        ->and(gridDay($response, $ira, '2026-12-08'))->toHaveKeys(['09:00', '09:30', '12:30', '17:30']);

    assertGridMatchesBookingPage($this, '2026-12-08', '2026-12-08');
});

it('explains why online booking is off: master, service or the whole booking page', function () {
    $offline = Seed::service($this->tenant, 60, ['name' => 'Корекція', 'position' => 1, 'is_bookable_online' => false]);
    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['is_bookable' => false]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 11:30', GRID_TZ));

    $response = gridSlots($this)->assertOk();
    $reasons = fn (string $staff, ?TestResponse $r = null) => array_map(fn (array $s) => $s[1], gridDay($r ?? $response, $staff, '2026-12-08'));

    // Майстер без онлайн-запису: що минуло — минуле, решта — онлайн-запис вимкнено.
    expect(gridStaff($response, $this->master['staff'])['online_booking'])->toBe('staff_disabled')
        ->and($reasons($this->master['staff']))->toBe([
            '09:00' => 'past', '10:00' => 'past', '11:00' => 'past', '12:00' => 'online_booking_off',
            '14:00' => 'online_booking_off', '15:00' => 'online_booking_off', '16:00' => 'online_booking_off', '17:00' => 'online_booking_off',
        ])
        ->and(gridStaff($response, $this->owner['staff'])['online_booking'])->toBe('enabled');

    // Послуга без онлайн-запису: сітка рахується, але не відкрита.
    $byService = gridSlots($this, ['service' => $offline, 'staff' => $this->owner['staff']])->assertOk()
        ->assertJsonPath('data.service_id', $offline)
        ->assertJsonPath('data.staff.0.online_booking', 'service_not_online');
    expect(array_values(array_unique($reasons($this->owner['staff'], $byService))))->toBe(['past', 'online_booking_off']);

    // Без тексту згоди сторінка запису недоступна всім.
    Seed::db()->table('consent_documents')->delete();
    $noPage = gridSlots($this)->assertOk();
    expect(array_column($noPage->json('data.staff'), 'online_booking'))->toBe(['booking_page_unavailable', 'booking_page_unavailable'])
        ->and(array_filter(array_merge(...array_map(fn (array $d) => $d['slots'], gridStaff($noPage, $this->owner['staff'])['days'])), fn (array $s) => $s['offered']))->toBe([]);
});

it('computes the grid for the service from the request, with its addons, for each master who performs it', function () {
    $pedicure = Seed::service($this->tenant, 90, ['name' => 'Педикюр', 'position' => 1]);
    $design = Seed::addon($this->tenant, [$pedicure], 30);
    Seed::staffService($this->tenant, $this->master['staff'], $pedicure, isEnabled: false);

    $response = gridSlots($this, ['service' => strtoupper($pedicure), 'addons' => [$design]])->assertOk()
        ->assertJsonPath('data.service_id', $pedicure)
        ->assertJsonPath('data.addon_ids', [$design])
        ->assertJsonPath('data.staff.0.service', ['id' => $pedicure, 'name' => 'Педикюр', 'duration_min' => 120])
        ->assertJsonPath('data.staff.0.days.0.slot_step_min', 120)
        ->assertJsonPath('data.staff.0.days.0.slots.0.start', '2026-12-08T09:00:00+02:00')
        ->assertJsonPath('data.staff.0.days.0.slots.0.end', '2026-12-08T11:00:00+02:00')
        // Марія педикюр не робить: рахувати нема для чого.
        ->assertJsonPath('data.staff.1.service', null)
        ->assertJsonPath('data.staff.1.online_booking', 'service_not_online')
        ->assertJsonPath('data.staff.1.days', [['date' => '2026-12-08', 'slot_step_min' => null, 'slots' => []]]);

    expect(gridDay($response, $this->owner['staff'], '2026-12-08'))->toHaveKeys(['09:00', '11:00', '14:00', '16:00']);
});

it('rejects a service, an addon or a period it cannot use', function () {
    $other = MasterApi::member('owner');
    $foreign = Seed::service($other['tenant']);
    $addon = Seed::addon($this->tenant, [$this->service]);

    gridSlots($this, ['service' => $foreign])->assertUnprocessable()->assertJsonValidationErrors(['service']);
    gridSlots($this, ['addons' => [$addon]])->assertUnprocessable()->assertJsonValidationErrors(['service']);
    gridSlots($this, ['service' => $addon])->assertUnprocessable()->assertJsonValidationErrors(['service']);
    gridSlots($this, ['service' => $this->service, 'addons' => [Seed::service($this->tenant, 30, ['kind' => 'addon'])]])
        ->assertUnprocessable()->assertJsonValidationErrors(['addons']);
    gridSlots($this, ['from' => '2026-12-08', 'to' => '2026-12-15'])->assertUnprocessable()->assertJsonValidationErrors(['to']);
    gridSlots($this, ['service' => 'not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors(['service']);

    expect(json_encode(gridSlots($this, ['service' => $foreign])->json()))->not->toContain($foreign);
});

it('shows the owner every active master and a studio master only themselves', function () {
    $masterToken = MasterApi::token($this->master['user'], $this->tenant);

    gridSlots($this)->assertOk()->assertJsonPath('data.staff.*.staff_id', [$this->owner['staff'], $this->master['staff']]);
    gridSlots($this, ['staff' => $this->master['staff']])->assertOk()->assertJsonPath('data.staff.*.staff_id', [$this->master['staff']]);
    gridSlots($this, [], $masterToken)->assertOk()->assertJsonPath('data.staff.*.staff_id', [$this->master['staff']]);
    gridSlots($this, ['staff' => $this->master['staff']], $masterToken)->assertOk();
    gridSlots($this, ['staff' => $this->owner['staff']], $masterToken)->assertForbidden()->assertJsonPath('code', 'forbidden');

    // Вимкнений власницею майстер зникає з сітки студії.
    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['is_active' => false]);
    gridSlots($this)->assertOk()->assertJsonPath('data.staff.*.staff_id', [$this->owner['staff']]);
});

it('gives the step of the rules of each date and an empty day off', function () {
    Seed::db()->table('booking_rules')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'date_from' => '2026-12-09', 'date_to' => '2026-12-09', 'slot_step_minutes' => 30,
    ]);

    $response = gridSlots($this, ['from' => '2026-12-08', 'to' => '2026-12-13', 'staff' => $this->owner['staff']])->assertOk();
    $days = collect(gridStaff($response, $this->owner['staff'])['days']);

    expect($days->pluck('date')->all())->toBe(['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'])
        ->and($days->pluck('slot_step_min')->all())->toBe([60, 30, 60, 60, 60, 60])
        ->and(array_keys(gridDay($response, $this->owner['staff'], '2026-12-09')))->toContain('09:30', '12:00', '17:00')
        // Субота й неділя — вихідні: день є, слотів немає.
        ->and($days->where('date', '2026-12-12')->first()['slots'])->toBe([]);
});

it('follows a new appointment at once', function () {
    expect(gridDay(gridSlots($this, ['staff' => $this->owner['staff']]), $this->owner['staff'], '2026-12-08'))->toHaveKey('12:00');

    app('auth')->forgetGuards();
    $this->withToken($this->ownerToken)->withHeader('Idempotency-Key', PublicApi::key())->postJson('/api/v1/appointments', [
        'client' => ['name' => 'Лена'], 'service_id' => $this->service, 'start' => '2026-12-08T12:00:00+02:00',
    ])->assertCreated();

    $after = gridSlots($this, ['staff' => $this->owner['staff']])->assertOk()->assertJsonPath('data.calendar_version', 1);

    // Запис 12–13: слота 12:00 більше немає, а ущільнення тягне вікна до нього (14:00 — впритул через перерву).
    expect(gridDay($after, $this->owner['staff'], '2026-12-08'))->toBe([
        '09:00' => [false, 'compaction'], '10:00' => [true, null], '11:00' => [true, null],
        '14:00' => [true, null], '15:00' => [false, 'compaction'], '16:00' => [false, 'compaction'], '17:00' => [false, 'compaction'],
    ]);
});

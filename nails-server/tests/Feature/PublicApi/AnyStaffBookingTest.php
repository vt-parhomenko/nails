<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * «Будь-який вільний майстер» на сторінці запису (арх. 6.4, 7.5; задача 1.2.4): вікна всіх майстрів, що виконують
 * вибір, — кожен зі своїм ущільненням, — злиті за часом; на запис сервер призначає майстра з найменшим gap, далі з
 * меншим навантаженням дня, далі за position. Лише в студії з allow_any_staff.
 *
 * Студія: Анна (position 1) і Богдана (position 2), обидві пн–пт 09:00–18:00, послуга 60 хв; ущільнення N = 3.
 * Гонки паралельних записів «будь-якого» — AnyStaffRaceTest.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->a = PublicApi::tenant(['mode' => 'studio'], ['compaction_enabled' => true, 'compaction_slots' => 3, 'allow_any_staff' => true]);
    Seed::db()->table('staff')->where('id', $this->a['staff'])->update(['display_name' => 'Анна', 'position' => 1]);
    $this->bohdana = Seed::staff($this->a['tenant'], null, ['display_name' => 'Богдана', 'position' => 2]);
    Seed::weeklyTemplate($this->a['tenant'], $this->bohdana, '2026-01-01', null, array_map(
        fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
        [1, 2, 3, 4, 5],
    ));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $query
 */
function anyStaffGet(object $test, string $path, array $query = []): TestResponse
{
    return $test->getJson("/api/public/v1/{$test->a['slug']}/availability/{$path}?".http_build_query(array_merge(['service' => $test->a['service']], $query)));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function anyStaffBook(object $test, string $time, array $overrides = []): TestResponse
{
    static $phone = 2_000_000;
    $phone++;

    return $test->withHeader('Idempotency-Key', PublicApi::key())->postJson(
        "/api/public/v1/{$test->a['slug']}/bookings",
        PublicApi::booking($test->a, PublicApi::TUESDAY." {$time}", array_merge(['staff_id' => null, 'phone' => "067{$phone}"], $overrides)),
    );
}

function anyStaffBusy(object $test, string $staffId, string $time, int $minutes = 60): void
{
    $start = CarbonImmutable::parse(PublicApi::TUESDAY." {$time}", PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment(
        $test->a['tenant'], $staffId, Seed::client($test->a['tenant']), $start->toIso8601String(), $start->addMinutes($minutes)->toIso8601String(),
    ));
}

/**
 * @return list<string>
 */
function anyStaffTimes(TestResponse $response): array
{
    return array_map(fn (array $slot) => CarbonImmutable::parse($slot['start'])->setTimezone(PublicApi::TZ)->format('H:i'), $response->json('data.slots'));
}

it('offers the union of the compacted windows of every master when no master is chosen', function () {
    anyStaffBusy($this, $this->a['staff'], '10:00');
    anyStaffBusy($this, $this->bohdana, '14:00');

    $response = anyStaffGet($this, 'slots', ['date' => PublicApi::TUESDAY])->assertOk()
        ->assertJsonPath('data.staff_id', null)
        ->assertJsonPath('data.duration_min', 60)
        ->assertJsonPath('data.price_is_from', false);

    // Анна (запис 10:00): 09, 11, 12. Богдана (запис 14:00): 13 і 15 впритул, далі 12 і 16 з gap 60 — раніше 12.
    expect(anyStaffTimes($response))->toBe(['09:00', '11:00', '12:00', '13:00', '15:00'])
        ->and(anyStaffGet($this, 'days', ['from' => PublicApi::MONDAY, 'to' => '2026-12-13'])->assertOk()->json('data'))
        ->toMatchArray(['staff_id' => null, 'days' => ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11']]);
});

it('assigns the master whose schedule stays the densest, then the one with fewer booked minutes', function () {
    anyStaffBusy($this, $this->a['staff'], '10:00');
    anyStaffBusy($this, $this->bohdana, '12:00');
    anyStaffBusy($this, $this->bohdana, '14:00', 120);

    // 11:00 впритул в обох → у Анни менше заброньованих хвилин (60 проти 180).
    anyStaffBook($this, '11:00')->assertCreated()->assertJsonPath('data.staff', ['id' => $this->a['staff'], 'display_name' => 'Анна']);
    // 13:00 є в обох, але в Богдани воно впритул між її записами (gap 0), а в Анни — за годину після 11–12.
    anyStaffBook($this, '13:00')->assertCreated()->assertJsonPath('data.staff.id', $this->bohdana);

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(5);
});

it('takes the master with the lower position when both days are empty and the next free one after that', function () {
    Seed::db()->table('staff')->where('id', $this->bohdana)->update(['position' => 0]);

    anyStaffBook($this, '09:00')->assertCreated()->assertJsonPath('data.staff.id', $this->bohdana);
    // 09:00 у Богдани вже зайнято — той самий час дістається Анні.
    anyStaffBook($this, '09:00')->assertCreated()->assertJsonPath('data.staff.id', $this->a['staff']);
    // Більше нікого: 409 з альтернативами «будь-якого».
    $conflict = anyStaffBook($this, '09:00')->assertConflict();

    expect($conflict->json('alternatives'))->toBe([
        ['start' => '2026-12-08T10:00:00+02:00', 'end' => '2026-12-08T11:00:00+02:00', 'staff_id' => $this->bohdana],
        ['start' => '2026-12-08T11:00:00+02:00', 'end' => '2026-12-08T12:00:00+02:00', 'staff_id' => $this->bohdana],
        ['start' => '2026-12-08T12:00:00+02:00', 'end' => '2026-12-08T13:00:00+02:00', 'staff_id' => $this->bohdana],
    ]);
});

it('uses the duration and price of the assigned master and reports "from" prices', function () {
    Seed::staffService($this->a['tenant'], $this->bohdana, $this->a['service'], 90, 70000);

    $response = anyStaffGet($this, 'slots', ['date' => PublicApi::TUESDAY])->assertOk()
        ->assertJsonPath('data.duration_min', 60)
        ->assertJsonPath('data.price_amount', 50000)
        ->assertJsonPath('data.price_is_from', true);

    // 09:00 — обидві з порожнім днем, першою Анна (position 1): кінець за її 60 хв.
    expect($response->json('data.slots.0'))->toBe(['start' => '2026-12-08T09:00:00+02:00', 'end' => '2026-12-08T10:00:00+02:00']);

    Seed::db()->table('staff')->where('id', $this->a['staff'])->update(['is_bookable' => false]);
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->increment('calendar_version');

    // Лишилася одна онлайн-майстриня — її обирають без «будь-якого».
    anyStaffBook($this, '10:30')->assertCreated()
        ->assertJsonPath('data.staff.id', $this->bohdana)
        ->assertJsonPath('data.total_duration_min', 90)
        ->assertJsonPath('data.total_price_amount', 70000)
        ->assertJsonPath('data.ends_at', '2026-12-08T12:00:00+02:00');
});

it('skips a master who does not perform the service', function () {
    Seed::staffService($this->a['tenant'], $this->a['staff'], $this->a['service'], isEnabled: false);

    anyStaffBook($this, '09:00')->assertCreated()->assertJsonPath('data.staff.id', $this->bohdana);
    anyStaffBook($this, '09:00')->assertConflict();
});

it('asks to choose a master when any staff is not allowed: solo mode, the rules or the date', function (string $case) {
    match ($case) {
        'solo mode' => Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['mode' => 'solo']),
        'rules' => Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['allow_any_staff' => false]),
    };

    anyStaffGet($this, 'slots', ['date' => PublicApi::TUESDAY])->assertUnprocessable()->assertJsonPath('errors.staff.0', __('booking.staff_required'));
    anyStaffBook($this, '09:00')->assertUnprocessable()->assertJsonPath('errors.staff_id.0', __('booking.staff_required'));
    // Обраний майстер — як завжди.
    anyStaffBook($this, '09:00', ['staff_id' => $this->bohdana])->assertCreated();
})->with(['solo mode', 'rules']);

it('allows any staff only on the dates of a period that enables it', function () {
    Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['allow_any_staff' => false]);
    Seed::db()->table('booking_rules')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $this->a['tenant'], 'date_from' => '2026-12-09', 'date_to' => '2026-12-10', 'allow_any_staff' => true,
    ]);

    expect(anyStaffGet($this, 'days', ['from' => PublicApi::MONDAY, 'to' => '2026-12-11'])->assertOk()->json('data.days'))->toBe(['2026-12-09', '2026-12-10']);
    anyStaffGet($this, 'slots', ['date' => PublicApi::TUESDAY])->assertUnprocessable()->assertJsonValidationErrors('staff');
    anyStaffBook($this, '09:00')->assertUnprocessable()->assertJsonValidationErrors('staff_id');
});

<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/v1/availability (арх. 7.4, 6.1–6.4; задача 1.2.4): вільні вікна для майстра — аудиторія STAFF, уся
 * сітка з recommended, «будь-який майстер» для власника, видимість у студії (майстер — лише свої вікна).
 *
 * Студія: власниця Олена (position 0) і майстриня Марія (position 1), обидві пн–пт 09:00–18:00; послуга 60 хв;
 * ущільнення N = 3, мінімальний час 120 хв. «Зараз» — понеділок 07.12.2026 08:00 за Києвом.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['position' => 1]);
    Seed::bookingRules($this->tenant, ['compaction_enabled' => true, 'compaction_slots' => 3, 'min_lead_minutes' => 120]);
    foreach ([$this->owner['staff'], $this->master['staff']] as $staff) {
        Seed::weeklyTemplate($this->tenant, $staff, '2026-12-01', null, array_map(fn (int $d) => [$d, '09:00', '18:00', 'work'], [1, 2, 3, 4, 5]));
    }
    $this->service = Seed::service($this->tenant, 60, ['price_amount' => 50000]);
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $query
 */
function staffAvailability(object $test, array $query = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->ownerToken)->getJson('/api/v1/availability?'.http_build_query(array_merge(
        ['service' => $test->service, 'from' => '2026-12-08', 'to' => '2026-12-08'],
        $query,
    )));
}

/**
 * @return array<string, array{bool, list<string>}> 'HH:MM' → [recommended, staff_ids]
 */
function staffAvailabilitySlots(TestResponse $response, int $day = 0): array
{
    $result = [];

    foreach ($response->json("data.days.{$day}.slots") as $slot) {
        $result[CarbonImmutable::parse($slot['start'])->setTimezone('Europe/Kyiv')->format('H:i')] = [$slot['recommended'], $slot['staff_ids']];
    }

    return $result;
}

it('returns every window of the own grid with the windows clients see marked recommended', function () {
    $start = CarbonImmutable::parse('2026-12-08 10:00', 'Europe/Kyiv');
    Seed::db()->table('appointments')->insert(Seed::appointment($this->tenant, $this->owner['staff'], Seed::client($this->tenant), $start->toIso8601String(), $start->addHour()->toIso8601String()));

    $response = staffAvailability($this)->assertOk()
        ->assertJsonPath('data.service_id', $this->service)
        ->assertJsonPath('data.addon_ids', [])
        ->assertJsonPath('data.staff_id', $this->owner['staff'])
        ->assertJsonPath('data.timezone', 'Europe/Kyiv')
        ->assertJsonPath('data.currency', 'UAH')
        ->assertJsonPath('data.staff', [['staff_id' => $this->owner['staff'], 'duration_min' => 60, 'price_amount' => 50000]])
        ->assertJsonPath('data.days.0.date', '2026-12-08')
        ->assertJsonPath('data.days.0.slots.0', [
            'start' => '2026-12-08T09:00:00+02:00', 'end' => '2026-12-08T10:00:00+02:00', 'recommended' => true, 'staff_ids' => [$this->owner['staff']],
        ]);

    $own = [$this->owner['staff']];
    expect(staffAvailabilitySlots($response))->toBe([
        '09:00' => [true, $own], '11:00' => [true, $own], '12:00' => [true, $own], '13:00' => [false, $own],
        '14:00' => [false, $own], '15:00' => [false, $own], '16:00' => [false, $own], '17:00' => [false, $own],
    ]);
});

it('ignores the minimum lead time and the horizon for the master, but not for recommended', function () {
    // Сьогодні 08:00, мінімальний час 2 год: клієнт побачить 10, 11, 12; майстер — усе з 09:00.
    $today = staffAvailability($this, ['from' => '2026-12-07', 'to' => '2026-12-07'])->assertOk();

    expect(array_keys(staffAvailabilitySlots($today)))->toHaveCount(9)
        ->and(array_keys(array_filter(staffAvailabilitySlots($today), fn (array $s) => $s[0])))->toBe(['10:00', '11:00', '12:00']);

    Seed::db()->table('booking_rules')->where('tenant_id', $this->tenant)->update(['horizon_days' => 1]);
    Seed::db()->table('tenants')->where('id', $this->tenant)->increment('calendar_version');
    $later = staffAvailability($this, ['from' => '2026-12-11', 'to' => '2026-12-11'])->assertOk();

    expect(staffAvailabilitySlots($later))->toHaveCount(9)
        ->and(array_filter(staffAvailabilitySlots($later), fn (array $s) => $s[0]))->toBe([]);
});

it('lets the owner ask for any master and lists who can take each window in assignment order', function () {
    $start = CarbonImmutable::parse('2026-12-08 12:00', 'Europe/Kyiv');
    Seed::db()->table('appointments')->insert(Seed::appointment($this->tenant, $this->master['staff'], Seed::client($this->tenant), $start->toIso8601String(), $start->addHour()->toIso8601String()));
    Seed::staffService($this->tenant, $this->master['staff'], $this->service, 90, 60000);

    $response = staffAvailability($this, ['staff' => 'any'])->assertOk()
        ->assertJsonPath('data.staff_id', null)
        ->assertJsonPath('data.staff', [
            ['staff_id' => $this->owner['staff'], 'duration_min' => 60, 'price_amount' => 50000],
            ['staff_id' => $this->master['staff'], 'duration_min' => 90, 'price_amount' => 60000],
        ]);
    $slots = staffAvailabilitySlots($response);
    $both = fn (string $first, string $second) => [$first, $second];

    // 10:30 — лише в Марії (90 хв, впритул перед її записом 12:00): кінець — за її тривалістю.
    expect($slots['10:30'])->toBe([true, [$this->master['staff']]])
        ->and($response->json('data.days.0.slots.2.start'))->toBe('2026-12-08T10:30:00+02:00')
        ->and($response->json('data.days.0.slots.2.end'))->toBe('2026-12-08T12:00:00+02:00')
        // 09:00: в Олени порожній день (gap невідомий), у Марії вже є запис (gap 90) → першою Марія.
        ->and($slots['09:00'][1])->toBe($both($this->master['staff'], $this->owner['staff']))
        // 13:00: у Марії впритул після запису → Марія.
        ->and($slots['13:00'][1])->toBe($both($this->master['staff'], $this->owner['staff']))
        // 10:00 — лише на сітці Олени (у Марії сітка 90 хв: 09:00, 10:30).
        ->and($slots['10:00'])->toBe([true, [$this->owner['staff']]]);
});

it('shows a studio master only their own windows', function () {
    $token = MasterApi::token($this->master['user'], $this->tenant);

    staffAvailability($this, [], $token)->assertOk()->assertJsonPath('data.staff_id', $this->master['staff']);
    staffAvailability($this, ['staff' => $this->master['staff']], $token)->assertOk();
    staffAvailability($this, ['staff' => $this->owner['staff']], $token)->assertForbidden()->assertJsonPath('code', 'forbidden');
    staffAvailability($this, ['staff' => 'any'], $token)->assertForbidden();
    // Власник бачить вікна будь-кого.
    staffAvailability($this, ['staff' => $this->master['staff']])->assertOk()->assertJsonPath('data.staff_id', $this->master['staff']);
});

it('frees the own time of the appointment being rescheduled and rejects one the member cannot see', function () {
    // Зауваження приймання 1.4: форма перенесення в застосунку показувала власний час запису зайнятим.
    $start = CarbonImmutable::parse('2026-12-08 10:00', 'Europe/Kyiv');
    $own = Seed::appointment($this->tenant, $this->owner['staff'], Seed::client($this->tenant), $start->toIso8601String(), $start->addHour()->toIso8601String());
    Seed::db()->table('appointments')->insert($own);
    $masterToken = MasterApi::token($this->master['user'], $this->tenant);

    expect(staffAvailabilitySlots(staffAvailability($this)->assertOk()))->not->toHaveKey('10:00');

    $response = staffAvailability($this, ['exclude_appointment_id' => strtoupper($own['id'])])->assertOk();
    // Без самого запису день порожній: ущільнення (N = 3) радить перші три вікна, як у кейсі арх. 6.6 «лише свій».
    expect(array_keys(staffAvailabilitySlots($response)))->toHaveCount(9)
        ->and(array_keys(array_filter(staffAvailabilitySlots($response), fn (array $s) => $s[0])))->toBe(['09:00', '10:00', '11:00']);

    // Майстер студії не бачить запису власниці, невідомий запис і не UUID — 422, id не повторюється у відповіді.
    $foreign = staffAvailability($this, ['exclude_appointment_id' => $own['id']], $masterToken)->assertUnprocessable()
        ->assertJsonPath('errors.exclude_appointment_id.0', __('scheduling.exclude_appointment_unknown'));
    expect((string) $foreign->getContent())->not->toContain($own['id']);
    staffAvailability($this, ['exclude_appointment_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('exclude_appointment_id');
    staffAvailability($this, ['exclude_appointment_id' => 'not-a-uuid'])->assertUnprocessable()->assertJsonValidationErrors('exclude_appointment_id');
});

it('offers services the clients cannot book online and validates the selection', function () {
    Seed::db()->table('services')->where('id', $this->service)->update(['is_bookable_online' => false]);
    $other = MasterApi::member('owner');

    staffAvailability($this)->assertOk()->assertJsonCount(9, 'data.days.0.slots');
    staffAvailability($this, ['service' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('errors.service.0', __('booking.service_inactive'));
    staffAvailability($this, ['addons' => [Seed::addon($this->tenant, [Seed::service($this->tenant)])]])->assertUnprocessable()->assertJsonValidationErrors('addons');
    staffAvailability($this, ['staff' => $other['staff']])->assertUnprocessable()->assertJsonPath('errors.staff.0', __('booking.staff_inactive'));
    staffAvailability($this, ['staff' => 'everyone'])->assertUnprocessable()->assertJsonValidationErrors('staff');
    staffAvailability($this, ['from' => '2026-12-01', 'to' => '2027-01-31'])->assertUnprocessable()->assertJsonValidationErrors('to');
    staffAvailability($this, ['service' => null])->assertUnprocessable()->assertJsonValidationErrors('service');
});

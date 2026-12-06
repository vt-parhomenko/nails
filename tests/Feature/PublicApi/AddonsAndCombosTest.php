<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Додаткові послуги й комбо на сторінці запису (арх. 6.1, 7.5; задача 1.2.4): вікно вміщує весь запис (основна чи
 * комбо + додаткові, з тривалістю й ціною майстра), запис має позицію на кожну послугу, а вибір, якого не можна
 * забронювати, дає 422 з полем addons / addon_ids.
 *
 * Соло: майстриня пн–пт 09:00–18:00, манікюр 60 хв за 500 ₴; ущільнення вимкнено.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->a = PublicApi::tenant();
    $this->design = Seed::addon($this->a['tenant'], [$this->a['service']], 30, ['name' => 'Дизайн', 'price_amount' => 20000]);
    $this->removal = Seed::addon($this->a['tenant'], [$this->a['service']], 15, ['name' => 'Зняття', 'price_amount' => 10000]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $query
 */
function addonSlots(object $test, array $query): TestResponse
{
    return $test->getJson("/api/public/v1/{$test->a['slug']}/availability/slots?".http_build_query(array_merge(
        ['service' => $test->a['service'], 'date' => PublicApi::TUESDAY],
        $query,
    )));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function addonBooking(object $test, string $time, array $overrides): TestResponse
{
    return $test->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$test->a['slug']}/bookings", PublicApi::booking($test->a, PublicApi::TUESDAY." {$time}", $overrides));
}

/**
 * @return list<string>
 */
function addonTimes(TestResponse $response): array
{
    return array_map(fn (array $slot) => CarbonImmutable::parse($slot['start'])->setTimezone(PublicApi::TZ)->format('H:i').'–'
        .CarbonImmutable::parse($slot['end'])->setTimezone(PublicApi::TZ)->format('H:i'), $response->json('data.slots'));
}

it('fits the service with its addons into every window and books one item per service', function () {
    $response = addonSlots($this, ['addons' => [$this->removal, $this->design]])->assertOk()
        ->assertJsonPath('data.addon_ids', [$this->design, $this->removal])
        ->assertJsonPath('data.duration_min', 105)
        ->assertJsonPath('data.price_amount', 80000);

    // 60 + 30 + 15 = 105 хв: вікна впритул з кроком 105.
    expect(addonTimes($response))->toBe(['09:00–10:45', '10:45–12:30', '12:30–14:15', '14:15–16:00', '16:00–17:45']);

    $booking = addonBooking($this, '10:45', ['addon_ids' => [$this->design, $this->removal]])->assertCreated()
        ->assertJsonPath('data.ends_at', '2026-12-08T12:30:00+02:00')
        ->assertJsonPath('data.total_duration_min', 105)
        ->assertJsonPath('data.total_price_amount', 80000)
        ->assertJsonPath('data.addons', [['id' => $this->design, 'name' => 'Дизайн'], ['id' => $this->removal, 'name' => 'Зняття']]);

    $appointment = Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->sole();
    $items = Seed::db()->table('appointment_items')->where('appointment_id', $appointment->id)->orderBy('position')
        ->get(['service_id', 'kind', 'name_snapshot', 'duration_min', 'price_amount', 'position'])
        ->map(fn ($row) => (array) $row)->all();

    expect($booking->json('data.staff.id'))->toBe($this->a['staff'])
        ->and($items)->toBe([
            ['service_id' => $this->a['service'], 'kind' => 'main', 'name_snapshot' => 'Манікюр з покриттям', 'duration_min' => 60, 'price_amount' => 50000, 'position' => 0],
            ['service_id' => $this->design, 'kind' => 'addon', 'name_snapshot' => 'Дизайн', 'duration_min' => 30, 'price_amount' => 20000, 'position' => 1],
            ['service_id' => $this->removal, 'kind' => 'addon', 'name_snapshot' => 'Зняття', 'duration_min' => 15, 'price_amount' => 10000, 'position' => 2],
        ])
        ->and(json_decode((string) Seed::db()->table('action_log')->where('entity_id', $appointment->id)->value('after'), true))
        ->toMatchArray(['addon_ids' => [$this->design, $this->removal], 'total_price_amount' => 80000]);
});

it('applies the price and duration of the master to the addons', function () {
    Seed::staffService($this->a['tenant'], $this->a['staff'], $this->design, 45, 30000);

    addonSlots($this, ['addons' => [$this->design]])->assertOk()
        ->assertJsonPath('data.duration_min', 105)
        ->assertJsonPath('data.price_amount', 80000);

    addonBooking($this, '09:00', ['addon_ids' => [$this->design]])->assertCreated()->assertJsonPath('data.total_duration_min', 105);
});

it('reports a "from" price when one of the chosen addons is priced "from" (task 1.3.2)', function () {
    Seed::db()->table('services')->where('id', $this->design)->update(['price_is_from' => true]);

    addonSlots($this, ['addons' => [$this->removal]])->assertOk()->assertJsonPath('data.price_is_from', false);
    addonSlots($this, ['addons' => [$this->design]])->assertOk()->assertJsonPath('data.price_is_from', true);
});

it('rejects addons that cannot be chosen for the service', function (string $case) {
    $addon = match ($case) {
        'unknown' => (string) Str::uuid(),
        'of another service' => Seed::addon($this->a['tenant'], [Seed::service($this->a['tenant'])]),
        'inactive' => $this->design,
        'not bookable online' => $this->removal,
        'a main service' => Seed::service($this->a['tenant']),
    };
    Seed::db()->table('services')->where('id', $this->design)->update(['is_active' => false]);
    Seed::db()->table('services')->where('id', $this->removal)->update(['is_bookable_online' => false]);

    addonSlots($this, ['addons' => [$addon]])->assertUnprocessable()->assertJsonPath('errors.addons.0', __('booking.addon_unavailable'));
    addonBooking($this, '09:00', ['addon_ids' => [$addon]])->assertUnprocessable()->assertJsonPath('errors.addon_ids.0', __('booking.addon_unavailable'));

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(0);
})->with(['unknown', 'of another service', 'inactive', 'not bookable online', 'a main service']);

it('refuses a master who does not perform one of the chosen addons', function () {
    Seed::staffService($this->a['tenant'], $this->a['staff'], $this->design, isEnabled: false);

    addonSlots($this, ['addons' => [$this->design]])->assertUnprocessable()->assertJsonValidationErrors('staff');
    addonBooking($this, '09:00', ['addon_ids' => [$this->design]])->assertUnprocessable()->assertJsonValidationErrors('staff_id');
});

it('offers a combo only where the whole combo fits and books it as one item with its own price', function () {
    $pedicure = Seed::service($this->a['tenant'], 60, ['name' => 'Педикюр']);
    $combo = Seed::combo($this->a['tenant'], [$this->a['service'], $pedicure], 120, ['name' => 'Манікюр + педикюр', 'price_amount' => 90000]);
    $start = CarbonImmutable::parse(PublicApi::TUESDAY.' 10:00', PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment($this->a['tenant'], $this->a['staff'], Seed::client($this->a['tenant']), $start->toIso8601String(), $start->addHour()->toIso8601String()));

    $response = addonSlots($this, ['service' => $combo])->assertOk()->assertJsonPath('data.duration_min', 120);

    // 09:00–11:00 перетнуло б запис 10:00: лише ті старти, де вільний увесь інтервал.
    expect(addonTimes($response))->toBe(['11:00–13:00', '13:00–15:00', '15:00–17:00']);

    addonBooking($this, '11:00', ['service_id' => $combo])->assertCreated()
        ->assertJsonPath('data.service', ['id' => $combo, 'name' => 'Манікюр + педикюр'])
        ->assertJsonPath('data.total_price_amount', 90000)
        ->assertJsonPath('data.ends_at', '2026-12-08T13:00:00+02:00');

    expect(Seed::db()->table('appointment_items')->where('service_id', $combo)->sole())
        ->toMatchObject(['kind' => 'combo', 'duration_min' => 120, 'price_amount' => 90000, 'position' => 0]);
});

it('refuses a combo when the master does not perform one of its items', function () {
    $pedicure = Seed::service($this->a['tenant'], 60, ['name' => 'Педикюр']);
    $combo = Seed::combo($this->a['tenant'], [$this->a['service'], $pedicure]);
    Seed::staffService($this->a['tenant'], $this->a['staff'], $pedicure, isEnabled: false);

    addonSlots($this, ['service' => $combo])->assertUnprocessable()->assertJsonPath('errors.staff.0', __('booking.staff_does_not_perform'));
});

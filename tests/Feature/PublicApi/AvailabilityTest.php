<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/public/v1/{slug}/availability/days|slots (задача 1.1.6, арх. 7.5): тенант за slug, аудиторія CLIENT,
 * рушій v0 (арх. 6.7), відповіді в часовому поясі тенанта, ізоляція тенантів.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    $this->a = PublicApi::tenant();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $query
 */
function publicGet(object $test, string $slug, string $path, array $query): TestResponse
{
    return $test->getJson("/api/public/v1/{$slug}/{$path}?".http_build_query($query));
}

it('lists the dates with free windows for the calendar, weekends excluded', function () {
    $response = publicGet($this, $this->a['slug'], 'availability/days', [
        'service' => $this->a['service'], 'from' => '2026-12-07', 'to' => '2026-12-14',
    ])->assertOk();

    expect($response->json('data'))->toBe([
        'service_id' => $this->a['service'],
        'addon_ids' => [],
        'staff_id' => $this->a['staff'],
        'timezone' => 'Europe/Kyiv',
        'from' => '2026-12-07',
        'to' => '2026-12-14',
        'days' => ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-14'],
    ])->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('drops the days before today, beyond the horizon and fully booked ones', function () {
    Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['horizon_days' => 3]);
    $client = Seed::client($this->a['tenant']);
    $start = CarbonImmutable::parse(PublicApi::TUESDAY.' 09:00', PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment(
        $this->a['tenant'], $this->a['staff'], $client, $start->toIso8601String(), $start->addHours(9)->toIso8601String(),
        ['total_duration_min' => 540],
    ));

    $response = publicGet($this, $this->a['slug'], 'availability/days', [
        'service' => $this->a['service'], 'from' => '2026-12-01', 'to' => '2026-12-31',
    ])->assertOk();

    // Сьогодні понеділок 07.12; горизонт 3 дні — до 10.12; вівторок зайнято повністю.
    expect($response->json('data.days'))->toBe(['2026-12-07', '2026-12-09', '2026-12-10']);
});

it('returns the windows of a day in tenant time after the minimum lead time', function () {
    Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['min_lead_minutes' => 120]);

    $response = publicGet($this, $this->a['slug'], 'availability/slots', [
        'service' => $this->a['service'], 'staff' => $this->a['staff'], 'date' => PublicApi::MONDAY,
    ])->assertOk();

    // Зараз 08:00, мінімальний час 2 год → з 10:00.
    expect($response->json('data'))->toMatchArray([
        'service_id' => $this->a['service'],
        'staff_id' => $this->a['staff'],
        'timezone' => 'Europe/Kyiv',
        'date' => PublicApi::MONDAY,
        'duration_min' => 60,
        'price_amount' => 50000,
        'currency' => 'UAH',
    ])->and($response->json('data.slots.0'))->toBe(['start' => '2026-12-07T10:00:00+02:00', 'end' => '2026-12-07T11:00:00+02:00'])
        ->and(array_column($response->json('data.slots'), 'start'))->toBe(array_map(
            fn (int $h) => sprintf('2026-12-07T%02d:00:00+02:00', $h),
            range(10, 17),
        ));
});

it('returns no windows for a date beyond the horizon or in the past', function (string $date) {
    publicGet($this, $this->a['slug'], 'availability/slots', ['service' => $this->a['service'], 'date' => $date])
        ->assertOk()
        ->assertJsonPath('data.slots', []);
})->with(['2026-12-04', '2027-03-01']);

it('rejects a service that cannot be booked online, addons and a staff member who does not take bookings', function (string $case, string $field) {
    $a = $this->a;
    $query = match ($case) {
        'unknown service' => ['service' => (string) Str::uuid()],
        'offline service' => ['service' => $a['service']],
        'addons' => ['service' => $a['service'], 'addons' => [(string) Str::uuid()]],
        'staff not bookable' => ['service' => $a['service'], 'staff' => $a['staff']],
        'missing date' => ['service' => $a['service'], 'date' => ''],
    };

    if ($case === 'offline service') {
        Seed::db()->table('services')->where('id', $a['service'])->update(['is_bookable_online' => false]);
    }

    if ($case === 'staff not bookable') {
        Seed::db()->table('staff')->where('id', $a['staff'])->update(['is_bookable' => false]);
    }

    $response = publicGet($this, $a['slug'], 'availability/slots', array_merge(['date' => PublicApi::TUESDAY], $query))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed');

    expect(array_keys($response->json('errors')))->toBe([$field]);
})->with([
    ['unknown service', 'service'],
    ['offline service', 'service'],
    ['addons', 'addons'],
    ['staff not bookable', 'staff'],
    ['missing date', 'date'],
]);

it('asks to choose the staff member when several take online bookings', function () {
    Seed::staff($this->a['tenant'], null, ['display_name' => 'Марія']);

    publicGet($this, $this->a['slug'], 'availability/days', ['service' => $this->a['service'], 'from' => PublicApi::MONDAY, 'to' => PublicApi::MONDAY])
        ->assertUnprocessable()
        ->assertJsonPath('errors.staff.0', __('booking.staff_required'));
});

it('limits the period of days', function () {
    publicGet($this, $this->a['slug'], 'availability/days', ['service' => $this->a['service'], 'from' => '2026-12-01', 'to' => '2027-02-15'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('to');
});

it('answers 404 for an unknown, reserved or suspended slug', function (string $slug) {
    if ($slug === 'suspended') {
        Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['status' => 'suspended']);
        $slug = $this->a['slug'];
    }

    publicGet($this, $slug, 'availability/days', ['service' => $this->a['service'], 'from' => PublicApi::MONDAY, 'to' => PublicApi::MONDAY])
        ->assertNotFound()
        ->assertJsonPath('code', 'not_found');
})->with(['nobody-here', 'admin', 'Master_A', 'suspended']);

it('does not show the data of another tenant through its slug', function () {
    $b = PublicApi::tenant();

    // Послуга й майстер тенанта B через slug тенанта A — як неіснуючі.
    publicGet($this, $this->a['slug'], 'availability/days', ['service' => $b['service'], 'from' => PublicApi::MONDAY, 'to' => PublicApi::MONDAY])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('service');

    publicGet($this, $this->a['slug'], 'availability/days', [
        'service' => $this->a['service'], 'staff' => $b['staff'], 'from' => PublicApi::MONDAY, 'to' => PublicApi::MONDAY,
    ])->assertUnprocessable()->assertJsonValidationErrors('staff');

    // Записи B не займають вікон A.
    $clientB = Seed::client($b['tenant']);
    $start = CarbonImmutable::parse(PublicApi::TUESDAY.' 09:00', PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment($b['tenant'], $b['staff'], $clientB, $start->toIso8601String(), $start->addHours(9)->toIso8601String()));

    expect(publicGet($this, $this->a['slug'], 'availability/slots', ['service' => $this->a['service'], 'date' => PublicApi::TUESDAY])->json('data.slots'))->toHaveCount(9)
        ->and(publicGet($this, $b['slug'], 'availability/slots', ['service' => $b['service'], 'date' => PublicApi::TUESDAY])->json('data.slots'))->toBe([]);
});

it('limits reads per IP and tenant', function () {
    config(['api.public.reads_per_minute' => 2]);
    $query = ['service' => $this->a['service'], 'from' => PublicApi::MONDAY, 'to' => PublicApi::MONDAY];

    publicGet($this, $this->a['slug'], 'availability/days', $query)->assertOk();
    publicGet($this, $this->a['slug'], 'availability/days', $query)->assertOk();
    publicGet($this, $this->a['slug'], 'availability/days', $query)
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'too_many_requests')
        ->assertHeader('Retry-After');
});

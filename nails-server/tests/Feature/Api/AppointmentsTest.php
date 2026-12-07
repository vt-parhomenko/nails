<?php

use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/v1/appointments (задача 1.1.8, арх. 7.1, 7.4, 5.6): період у датах тенанта, курсорні сторінки,
 * ізоляція тенантів і видимість у студії.
 */

/**
 * @param  array<string, mixed>  $attributes
 */
function seedAppointment(string $tenant, string $staff, string $client, string $startsAtUtc, int $minutes = 60, array $attributes = []): string
{
    $start = new DateTimeImmutable($startsAtUtc, new DateTimeZone('UTC'));
    $row = Seed::appointment($tenant, $staff, $client, $start->format('Y-m-d H:i:sP'), $start->modify("+{$minutes} minutes")->format('Y-m-d H:i:sP'), $attributes);
    Seed::db()->table('appointments')->insert($row);

    return $row['id'];
}

beforeEach(function () {
    $this->a = MasterApi::member();
    $this->clientA = Seed::client($this->a['tenant'], '+380671112233');
    $this->serviceA = Seed::service($this->a['tenant']);
});

function getAppointments(object $test, string $token, array $query): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token)->getJson('/api/v1/appointments?'.http_build_query($query));
}

it('lists appointments starting within the local dates of the tenant, in tenant time', function () {
    // Europe/Kyiv, грудень: UTC+2. 06.12 22:30Z = 07.12 00:30 за Києвом; 07.12 22:30Z = 08.12 00:30.
    $early = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-06 22:30');
    $morning = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-07 08:00', 90, [
        'total_duration_min' => 90, 'total_price_amount' => 65000, 'client_name_snapshot' => 'Іра', 'staff_note' => 'Френч',
    ]);
    seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-07 22:30');
    Seed::appointmentItem($this->a['tenant'], $morning, $this->serviceA, ['name_snapshot' => 'Манікюр з покриттям', 'duration_min' => 90, 'price_amount' => 65000]);

    $response = getAppointments($this, MasterApi::token($this->a['user'], $this->a['tenant']), ['from' => '2026-12-07', 'to' => '2026-12-07'])
        ->assertOk()
        ->assertJsonPath('meta.next_cursor', null)
        ->assertJsonCount(2, 'data');

    expect($response->json('data.*.id'))->toBe([$early, $morning])
        ->and($response->json('data.0.starts_at'))->toBe('2026-12-07T00:30:00+02:00')
        ->and($response->json('data.1'))->toMatchArray([
            'id' => $morning,
            'staff_id' => $this->a['staff'],
            'status' => 'confirmed',
            'source' => 'web',
            'starts_at' => '2026-12-07T10:00:00+02:00',
            'ends_at' => '2026-12-07T11:30:00+02:00',
            'buffer_before_min' => 0,
            'buffer_after_min' => 0,
            'client' => ['id' => $this->clientA, 'display_name' => 'Ірина', 'phone' => '+380671112233'],
            'client_name_snapshot' => 'Іра',
            'items' => [[
                'service_id' => $this->serviceA,
                'name' => 'Манікюр з покриттям',
                'kind' => 'main',
                'duration_min' => 90,
                'price_amount' => 65000,
            ]],
            'total_duration_min' => 90,
            'total_price_amount' => 65000,
            'final_price_amount' => null,
            'currency' => 'UAH',
            'client_comment' => null,
            'staff_note' => 'Френч',
            'version' => 1,
        ]);
});

it('pages through appointments with a cursor without gaps or repeats', function () {
    $staff2 = Seed::staff($this->a['tenant']);
    $expected = [];

    // Однаковий час у двох майстрів і скасований запис у той самий слот: порядок — starts_at, потім id.
    foreach (['08:00', '09:00', '10:00', '11:00'] as $time) {
        $expected[] = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, "2026-12-08 {$time}");
        $expected[] = seedAppointment($this->a['tenant'], $staff2, $this->clientA, "2026-12-08 {$time}");
    }
    $expected[] = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-08 11:00', attributes: ['status' => 'cancelled']);

    usort($expected, fn (string $x, string $y): int => strcmp(
        Seed::db()->table('appointments')->where('id', $x)->value('starts_at').$x,
        Seed::db()->table('appointments')->where('id', $y)->value('starts_at').$y,
    ));

    $token = MasterApi::token($this->a['user'], $this->a['tenant']);
    $seen = [];
    $cursor = null;
    $pages = 0;

    do {
        $response = getAppointments($this, $token, array_filter(['from' => '2026-12-08', 'to' => '2026-12-08', 'per_page' => 2, 'cursor' => $cursor]))
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2);
        $seen = array_merge($seen, $response->json('data.*.id'));
        $cursor = $response->json('meta.next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($seen)->toBe($expected)->and($pages)->toBe(5);
});

it('gives a token of tenant A zero appointments of tenant B', function () {
    $b = MasterApi::member();
    $clientB = Seed::client($b['tenant']);
    seedAppointment($b['tenant'], $b['staff'], $clientB, '2026-12-07 08:00');
    $own = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-07 08:00');

    $tokenA = MasterApi::token($this->a['user'], $this->a['tenant']);

    expect(getAppointments($this, $tokenA, ['from' => '2026-12-01', 'to' => '2026-12-31'])->assertOk()->json('data.*.id'))
        ->toBe([$own])
        // Навіть із фільтром за майстром B: RLS не показує чужих рядків.
        ->and(getAppointments($this, $tokenA, ['from' => '2026-12-01', 'to' => '2026-12-31', 'staff' => $b['staff']])->assertOk()->json('data'))
        ->toBe([]);
});

it('shows a studio master only their own appointments and the owner everyone', function () {
    $master = MasterApi::member('master', tenantId: $this->a['tenant'], name: 'Ірина');
    $ownerAppointment = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-07 08:00');
    $masterAppointment = seedAppointment($this->a['tenant'], $master['staff'], $this->clientA, '2026-12-07 09:00');
    $period = ['from' => '2026-12-07', 'to' => '2026-12-07'];

    $ownerToken = MasterApi::token($this->a['user'], $this->a['tenant']);
    $masterToken = MasterApi::token($master['user'], $master['tenant']);

    expect(getAppointments($this, $ownerToken, $period)->json('data.*.id'))->toBe([$ownerAppointment, $masterAppointment])
        ->and(getAppointments($this, $ownerToken, $period + ['staff' => $master['staff']])->json('data.*.id'))->toBe([$masterAppointment])
        ->and(getAppointments($this, $masterToken, $period)->json('data.*.id'))->toBe([$masterAppointment]);

    getAppointments($this, $masterToken, $period + ['staff' => $this->a['staff']])
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

it('filters by status', function () {
    $pending = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-07 08:00', attributes: ['status' => 'pending']);
    seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-07 10:00');
    $cancelled = seedAppointment($this->a['tenant'], $this->a['staff'], $this->clientA, '2026-12-07 12:00', attributes: ['status' => 'cancelled']);

    $response = getAppointments($this, MasterApi::token($this->a['user'], $this->a['tenant']), [
        'from' => '2026-12-07', 'to' => '2026-12-07', 'status' => ['pending', 'cancelled'],
    ]);

    expect($response->assertOk()->json('data.*.id'))->toBe([$pending, $cancelled]);
});

it('validates the period and the filters', function (array $query, array $fields) {
    getAppointments($this, MasterApi::token($this->a['user'], $this->a['tenant']), $query)
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors($fields);
})->with([
    'no period' => [[], ['from', 'to']],
    'not a date' => [['from' => '07.12.2026', 'to' => '2026-12-07'], ['from']],
    'end before start' => [['from' => '2026-12-07', 'to' => '2026-12-06'], ['to']],
    'longer than a year' => [['from' => '2026-01-01', 'to' => '2027-01-02'], ['to']],
    'unknown status' => [['from' => '2026-12-07', 'to' => '2026-12-07', 'status' => ['done']], ['status.0']],
    'page too big' => [['from' => '2026-12-07', 'to' => '2026-12-07', 'per_page' => 500], ['per_page']],
    'staff is not a uuid' => [['from' => '2026-12-07', 'to' => '2026-12-07', 'staff' => 'olena'], ['staff']],
]);

it('rejects an expired token with 401', function () {
    getAppointments($this, MasterApi::token($this->a['user'], $this->a['tenant'], '-1 second'), ['from' => '2026-12-07', 'to' => '2026-12-07'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');
});

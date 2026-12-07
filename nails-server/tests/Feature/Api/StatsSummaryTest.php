<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/v1/stats/summary (задача 1.2.10, арх. 7.4): критерій — на фікстурі очікувані виручка (за final_price_amount
 * виконаних записів), скасування за актором, джерела, нові й повторні клієнти.
 *
 * Студія: власниця Олена й майстриня Марія. «Зараз» — 20.12.2026 12:00 за Києвом, період — грудень 2026.
 * Записи вставлено напряму (статус, суми, актор скасування, джерело — як після відповідних дій); окремий тест
 * проводить запис через справжні дії API майстра.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    Seed::bookingRules($this->tenant);
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
    $o = $this->owner['staff'];
    $m = $this->master['staff'];

    $this->manicure = Seed::service($this->tenant, 60, ['name' => 'Манікюр']);
    $this->pedicure = Seed::service($this->tenant, 60, ['name' => 'Педикюр', 'price_amount' => 60000]);
    $this->design = Seed::addon($this->tenant, [$this->manicure], 30, ['price_amount' => 10000]);
    $this->combo = Seed::combo($this->tenant, [$this->manicure, $this->pedicure]);

    $c = [];
    foreach (range(1, 6) as $i) {
        $c[$i] = Seed::client($this->tenant, '+38067555000'.$i);
    }
    $this->clients = $c;

    $manicure = [$this->manicure, 'main', 'Манікюр', 50000];
    $classic = [$this->manicure, 'main', 'Манікюр класичний', 50000];
    $design = [$this->design, 'addon', 'Дизайн', 10000];
    $combo = [$this->combo, 'combo', 'Манікюр + педикюр', 90000];
    $pedicure = [$this->pedicure, 'main', 'Педикюр', 60000];

    // До періоду: c1 був у Олени (двічі, зокрема о 23:30 останнього дня листопада), c3 — у Марії; скасований запис c2 —
    // не візит.
    statsAppointment($this, $c[1], $o, '2026-11-10 10:00', 'completed', [$manicure], ['final_price_amount' => 50000]);
    statsAppointment($this, $c[1], $o, '2026-11-30 23:30', 'completed', [$manicure], ['final_price_amount' => 40000]);
    statsAppointment($this, $c[2], $m, '2026-11-12 10:00', 'cancelled', [$manicure], ['cancelled_by' => 'client_web']);
    statsAppointment($this, $c[3], $m, '2026-11-15 10:00', 'completed', [$pedicure], ['final_price_amount' => 60000]);

    // Грудень.
    statsAppointment($this, $c[1], $o, '2026-12-01 00:30', 'completed', [$manicure, $design], ['final_price_amount' => 55000, 'referral_src' => 'qr']);
    statsAppointment($this, $c[2], $o, '2026-12-03 10:00', 'completed', [$classic], ['final_price_amount' => 45000, 'source' => 'staff_app', 'created_by_type' => 'staff']);
    statsAppointment($this, $c[3], $o, '2026-12-04 10:00', 'completed', [$combo], ['final_price_amount' => 90000, 'referral_src' => 'ig']);
    statsAppointment($this, $c[4], $m, '2026-12-05 10:00', 'completed', [$pedicure], ['final_price_amount' => 60000, 'referral_src' => 'link']);
    statsAppointment($this, $c[5], $m, '2026-12-06 10:00', 'no_show', [$manicure], ['referral_src' => 'qr']);
    statsAppointment($this, $c[2], $m, '2026-12-07 10:00', 'cancelled', [$manicure], ['cancelled_by' => 'client_web', 'referral_src' => 'qr']);
    statsAppointment($this, $c[4], $o, '2026-12-08 10:00', 'cancelled', [$manicure], ['cancelled_by' => 'staff', 'source' => 'staff_app', 'created_by_type' => 'staff']);
    statsAppointment($this, $c[5], $o, '2026-12-09 10:00', 'cancelled', [$manicure], ['cancelled_by' => 'system']);
    statsAppointment($this, $c[1], $m, '2026-12-10 10:00', 'declined', [$manicure], ['referral_src' => 'link']);
    statsAppointment($this, $c[1], $m, '2026-12-11 10:00', 'completed', [$manicure, $design], ['final_price_amount' => 50000, 'referral_src' => 'qr']);
    statsAppointment($this, $c[3], $m, '2026-12-22 10:00', 'confirmed', [$pedicure], ['source' => 'staff_voice', 'created_by_type' => 'master_agent']);
    statsAppointment($this, $c[6], $o, '2026-12-23 10:00', 'pending', [$manicure], ['source' => 'telegram_mini_app', 'referral_src' => 'tg', 'created_by_type' => 'client_tg_app']);

    // Після періоду.
    statsAppointment($this, $c[6], $o, '2027-01-01 00:00', 'confirmed', [$manicure]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * Запис із позиціями [service_id, kind, name, price] у тенанті тесту; час — локальний київський.
 *
 * @param  list<array{string, string, string, int}>  $items
 * @param  array<string, mixed>  $attributes
 */
function statsAppointment(object $test, string $clientId, string $staffId, string $localStart, string $status, array $items, array $attributes = []): string
{
    $start = CarbonImmutable::parse($localStart, 'Europe/Kyiv');
    $total = array_sum(array_column($items, 3));
    $row = Seed::appointment($test->tenant, $staffId, $clientId, $start->toIso8601String(), $start->addHour()->toIso8601String(), array_merge([
        'status' => $status,
        'total_price_amount' => $total,
        'cancelled_at' => $status === 'cancelled' ? $start->subDay()->toIso8601String() : null,
    ], $attributes));
    Seed::db()->table('appointments')->insert($row);

    foreach ($items as $position => [$serviceId, $kind, $name, $price]) {
        Seed::appointmentItem($test->tenant, $row['id'], $serviceId, ['kind' => $kind, 'name_snapshot' => $name, 'price_amount' => $price, 'position' => $position]);
    }

    return $row['id'];
}

function statsApi(object $test, string $token, string $query): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token)->getJson('/api/v1/stats/summary?'.$query);
}

it('sums the studio December: statuses, revenue, cancellations by actor, top services, sources and clients', function () {
    statsApi($this, $this->ownerToken, 'from=2026-12-01&to=2026-12-31')
        ->assertOk()
        ->assertExactJson(['data' => [
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'staff_id' => null,
            'timezone' => 'Europe/Kyiv',
            'currency' => 'UAH',
            'appointments' => ['total' => 12, 'pending' => 1, 'confirmed' => 1, 'completed' => 5, 'cancelled' => 3, 'declined' => 1, 'no_show' => 1],
            'cancellations' => [
                'total' => 3,
                'by_client' => 1,
                'by_staff' => 1,
                'by_other' => 1,
                'by_actor' => [
                    ['actor' => 'client_web', 'appointments' => 1],
                    ['actor' => 'staff', 'appointments' => 1],
                    ['actor' => 'system', 'appointments' => 1],
                ],
            ],
            // 550 + 450 + 900 + 600 + 500 ₴ — фактичні суми, а не ціни записів; листопад (зокрема 30.11 о 23:30) не входить.
            'revenue_amount' => 300000,
            'average_check_amount' => 60000,
            'top_services' => [
                ['service_id' => $this->manicure, 'name' => 'Манікюр', 'kind' => 'main', 'visits' => 3],
                ['service_id' => $this->design, 'name' => 'Дизайн', 'kind' => 'addon', 'visits' => 2],
                ['service_id' => $this->combo, 'name' => 'Манікюр + педикюр', 'kind' => 'combo', 'visits' => 1],
                ['service_id' => $this->pedicure, 'name' => 'Педикюр', 'kind' => 'main', 'visits' => 1],
            ],
            'sources' => [
                ['source' => 'web', 'referral_src' => 'qr', 'appointments' => 4],
                ['source' => 'staff_app', 'referral_src' => null, 'appointments' => 2],
                ['source' => 'web', 'referral_src' => 'link', 'appointments' => 2],
                ['source' => 'staff_voice', 'referral_src' => null, 'appointments' => 1],
                ['source' => 'telegram_mini_app', 'referral_src' => 'tg', 'appointments' => 1],
                ['source' => 'web', 'referral_src' => null, 'appointments' => 1],
                ['source' => 'web', 'referral_src' => 'ig', 'appointments' => 1],
            ],
            // Візити в грудні: c1–c6. Раніше бували c1 і c3; c2 мав лише скасований запис.
            'clients' => ['total' => 6, 'new' => 4, 'returning' => 2],
        ]]);
});

it('counts one master for the owner: returning means an earlier visit to that master', function () {
    $response = statsApi($this, $this->ownerToken, "from=2026-12-01&to=2026-12-31&staff={$this->owner['staff']}")->assertOk();

    expect($response->json('data'))->toMatchArray([
        'staff_id' => $this->owner['staff'],
        'appointments' => ['total' => 6, 'pending' => 1, 'confirmed' => 0, 'completed' => 3, 'cancelled' => 2, 'declined' => 0, 'no_show' => 0],
        'revenue_amount' => 190000,
        // 1900 ₴ / 3 = 633,33 ₴ — до копійки.
        'average_check_amount' => 63333,
        // c3 до Олени не ходив (лише до Марії), тож для неї він новий.
        'clients' => ['total' => 4, 'new' => 3, 'returning' => 1],
    ])->and($response->json('data.cancellations'))->toMatchArray(['total' => 2, 'by_client' => 0, 'by_staff' => 1, 'by_other' => 1])
        // Назва — з найновішого запису Олени (03.12), а не студії.
        ->and($response->json('data.top_services.0'))->toBe(['service_id' => $this->manicure, 'name' => 'Манікюр класичний', 'kind' => 'main', 'visits' => 2]);
});

it('keeps the statistics of a deactivated master for the owner', function () {
    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['is_active' => false]);

    statsApi($this, $this->ownerToken, "from=2026-12-01&to=2026-12-31&staff={$this->master['staff']}")->assertOk()
        ->assertJsonPath('data.revenue_amount', 110000);
});

it('shows a studio master only the own statistics', function () {
    $own = statsApi($this, $this->masterToken, 'from=2026-12-01&to=2026-12-31')->assertOk();

    expect($own->json('data'))->toMatchArray([
        'staff_id' => $this->master['staff'],
        'appointments' => ['total' => 6, 'pending' => 0, 'confirmed' => 1, 'completed' => 2, 'cancelled' => 1, 'declined' => 1, 'no_show' => 1],
        'revenue_amount' => 110000,
        'average_check_amount' => 55000,
        'clients' => ['total' => 4, 'new' => 3, 'returning' => 1],
    ]);

    statsApi($this, $this->masterToken, "from=2026-12-01&to=2026-12-31&staff={$this->master['staff']}")->assertOk()
        ->assertJsonPath('data.revenue_amount', 110000);
    statsApi($this, $this->masterToken, "from=2026-12-01&to=2026-12-31&staff={$this->owner['staff']}")->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

it('gives zeros and no average check for an empty period', function () {
    $empty = [
        'appointments' => ['total' => 0, 'pending' => 0, 'confirmed' => 0, 'completed' => 0, 'cancelled' => 0, 'declined' => 0, 'no_show' => 0],
        'cancellations' => ['total' => 0, 'by_client' => 0, 'by_staff' => 0, 'by_other' => 0, 'by_actor' => []],
        'revenue_amount' => 0,
        'average_check_amount' => null,
        'top_services' => [],
        'sources' => [],
        'clients' => ['total' => 0, 'new' => 0, 'returning' => 0],
    ];

    expect(statsApi($this, $this->ownerToken, 'from=2026-10-01&to=2026-10-31')->assertOk()->json('data'))->toMatchArray($empty);
});

it('takes the period boundaries in the tenant time zone', function () {
    // 01.12 00:30 за Києвом — це ще 30.11 за UTC, а 30.11 23:30 за Києвом — уже 30.11 21:30 UTC.
    $response = statsApi($this, $this->ownerToken, 'from=2026-11-30&to=2026-11-30')->assertOk();

    expect($response->json('data.appointments.completed'))->toBe(1)
        ->and($response->json('data.revenue_amount'))->toBe(40000);
    expect(statsApi($this, $this->ownerToken, 'from=2026-12-01&to=2026-12-01')->json('data.revenue_amount'))->toBe(55000);
});

it('follows the real appointment actions of the master API', function () {
    $create = function (string $start): string {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        return $this->withToken($this->ownerToken)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/v1/appointments', [
                'client' => ['name' => 'Нова клієнтка', 'phone' => '0675550099'],
                'service_id' => $this->manicure,
                'start' => $start,
                'outside_hours' => true,
            ])->assertCreated()->json('data.id');
    };
    $action = function (string $id, string $name, array $body = []): void {
        app('auth')->forgetGuards();
        $this->flushHeaders();
        $this->withToken($this->ownerToken)->postJson("/api/v1/appointments/{$id}/{$name}", $body)->assertOk();
    };

    $done = $create('2026-12-15T10:00:00+02:00');
    $cancelled = $create('2026-12-16T10:00:00+02:00');
    $action($done, 'complete', ['final_price_amount' => 70000]);
    $action($cancelled, 'cancel', ['reason' => 'client_cancelled']);

    $response = statsApi($this, $this->ownerToken, 'from=2026-12-01&to=2026-12-31')->assertOk();

    // Скасував майстер (причина — зі слів клієнта, але актор — staff); нова клієнтка — новий клієнт.
    expect($response->json('data.appointments'))->toMatchArray(['total' => 14, 'completed' => 6, 'cancelled' => 4])
        ->and($response->json('data.revenue_amount'))->toBe(370000)
        ->and($response->json('data.cancellations'))->toMatchArray(['by_client' => 1, 'by_staff' => 2, 'by_other' => 1])
        ->and($response->json('data.sources.0'))->toBe(['source' => 'staff_app', 'referral_src' => null, 'appointments' => 4])
        ->and($response->json('data.clients'))->toBe(['total' => 7, 'new' => 5, 'returning' => 2]);
});

it('never counts another tenant', function () {
    $other = MasterApi::member('owner');
    $client = Seed::client($other['tenant']);
    $row = Seed::appointment($other['tenant'], $other['staff'], $client, '2026-12-05T10:00:00+02:00', '2026-12-05T11:00:00+02:00', [
        'status' => 'completed', 'final_price_amount' => 999900,
    ]);
    Seed::db()->table('appointments')->insert($row);

    statsApi($this, $this->ownerToken, 'from=2026-12-01&to=2026-12-31')->assertOk()
        ->assertJsonPath('data.revenue_amount', 300000)
        ->assertJsonPath('data.appointments.total', 12);
    // Майстер іншого тенанта для власниці — невідомий майстер, як і вигаданий id.
    statsApi($this, $this->ownerToken, "from=2026-12-01&to=2026-12-31&staff={$other['staff']}")->assertUnprocessable()
        ->assertJsonValidationErrors(['staff'])
        ->assertJsonMissing(['staff_id' => $other['staff']]);
    statsApi($this, $this->ownerToken, 'from=2026-12-01&to=2026-12-31&staff='.Str::uuid())->assertUnprocessable()
        ->assertJsonValidationErrors(['staff']);
});

it('validates the period', function (string $query, string $field) {
    statsApi($this, $this->ownerToken, $query)->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'no dates' => ['', 'from'],
    'end before start' => ['from=2026-12-31&to=2026-12-01', 'to'],
    'longer than a year' => ['from=2026-01-01&to=2027-01-02', 'to'],
    'bad staff' => ['from=2026-12-01&to=2026-12-31&staff=olena', 'staff'],
]);

<?php

use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/v1/calendar (задача 1.1.8, арх. 7.4, 10.7): мінімальний календар — робочий час і перерви з тижневого
 * шаблону та записи по днях.
 */

beforeEach(function () {
    $this->a = MasterApi::member();
    $this->client = Seed::client($this->a['tenant']);
    // Пн–пт 09:00–18:00 з перервою 13:00–14:00, діє з 01.12.2026.
    $intervals = [];
    foreach (range(1, 5) as $weekday) {
        $intervals[] = [$weekday, '09:00', '18:00', 'work'];
        $intervals[] = [$weekday, '13:00', '14:00', 'break'];
    }
    Seed::weeklyTemplate($this->a['tenant'], $this->a['staff'], '2026-12-01', null, $intervals);
});

function getCalendar(object $test, string $token, array $query): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token)->getJson('/api/v1/calendar?'.http_build_query($query));
}

it('expands working time, breaks and appointments of each day in tenant time', function () {
    // Пн 07.12.2026 10:00 за Києвом (08:00Z) — активний запис; скасований не показується.
    $active = Seed::appointment($this->a['tenant'], $this->a['staff'], $this->client, '2026-12-07 08:00:00+00', '2026-12-07 09:30:00+00', [
        'buffer_after_min' => 15, 'client_name_snapshot' => 'Іра',
    ]);
    Seed::db()->table('appointments')->insert($active);
    Seed::db()->table('appointments')->insert(Seed::appointment($this->a['tenant'], $this->a['staff'], $this->client, '2026-12-07 12:00:00+00', '2026-12-07 13:00:00+00', ['status' => 'cancelled']));
    Seed::appointmentItem($this->a['tenant'], $active['id'], Seed::service($this->a['tenant']), ['name_snapshot' => 'Манікюр']);

    $response = getCalendar($this, MasterApi::token($this->a['user'], $this->a['tenant']), ['from' => '2026-12-06', 'to' => '2026-12-07'])
        ->assertOk()
        ->assertJsonPath('data.from', '2026-12-06')
        ->assertJsonPath('data.to', '2026-12-07')
        ->assertJsonPath('data.timezone', 'Europe/Kyiv')
        ->assertJsonPath('data.calendar_version', 0);

    // Неділя 06.12 — вихідний за шаблоном.
    expect($response->json('data.days.0'))->toBe([
        'date' => '2026-12-06',
        'staff' => [['staff_id' => $this->a['staff'], 'work_intervals' => [], 'breaks' => [], 'appointments' => []]],
    ])->and($response->json('data.days.1'))->toBe([
        'date' => '2026-12-07',
        'staff' => [[
            'staff_id' => $this->a['staff'],
            'work_intervals' => [
                ['start' => '2026-12-07T09:00:00+02:00', 'end' => '2026-12-07T13:00:00+02:00'],
                ['start' => '2026-12-07T14:00:00+02:00', 'end' => '2026-12-07T18:00:00+02:00'],
            ],
            'breaks' => [['start' => '2026-12-07T13:00:00+02:00', 'end' => '2026-12-07T14:00:00+02:00']],
            'appointments' => [[
                'id' => $active['id'],
                'status' => 'confirmed',
                'starts_at' => '2026-12-07T10:00:00+02:00',
                'ends_at' => '2026-12-07T11:30:00+02:00',
                'buffer_before_min' => 0,
                'buffer_after_min' => 15,
                // Ім'я клієнта, як його записав майстер, а не з форми.
                'client_name' => 'Ірина',
                'service_names' => ['Манікюр'],
            ]],
        ]],
    ]);
});

it('converts working time to UTC offsets across the DST change', function () {
    // 28.03.2027 (неділя) Київ переходить на літній час; пн 29.03 — уже +03:00.
    $response = getCalendar($this, MasterApi::token($this->a['user'], $this->a['tenant']), ['from' => '2027-03-26', 'to' => '2027-03-29'])
        ->assertOk();

    expect($response->json('data.days.0.staff.0.work_intervals.0.start'))->toBe('2027-03-26T09:00:00+02:00')
        ->and($response->json('data.days.3.staff.0.work_intervals.0.start'))->toBe('2027-03-29T09:00:00+03:00');
});

it('shows all active staff to a studio owner and only the own day to a master', function () {
    $master = MasterApi::member('master', tenantId: $this->a['tenant']);
    $period = ['from' => '2026-12-07', 'to' => '2026-12-07'];

    $ownerResponse = getCalendar($this, MasterApi::token($this->a['user'], $this->a['tenant']), $period)->assertOk();
    expect($ownerResponse->json('data.days.0.staff.*.staff_id'))->toEqualCanonicalizing([$this->a['staff'], $master['staff']]);

    $masterToken = MasterApi::token($master['user'], $master['tenant']);
    expect(getCalendar($this, $masterToken, $period)->assertOk()->json('data.days.0.staff.*.staff_id'))->toBe([$master['staff']]);

    getCalendar($this, $masterToken, $period + ['staff' => $this->a['staff']])->assertForbidden();
});

it('never shows another tenant', function () {
    $b = MasterApi::member();
    Seed::db()->table('appointments')->insert(Seed::appointment($b['tenant'], $b['staff'], Seed::client($b['tenant']), '2026-12-07 08:00:00+00', '2026-12-07 09:00:00+00'));

    $response = getCalendar($this, MasterApi::token($this->a['user'], $this->a['tenant']), ['from' => '2026-12-07', 'to' => '2026-12-07', 'staff' => $b['staff']])
        ->assertOk();

    expect($response->json('data.days.0.staff'))->toBe([]);
});

it('limits the period to 42 days', function () {
    getCalendar($this, MasterApi::token($this->a['user'], $this->a['tenant']), ['from' => '2026-12-01', 'to' => '2027-01-12'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.to.0', 'Період може тривати щонайбільше 42 днів.');
});

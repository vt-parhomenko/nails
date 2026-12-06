<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Видимість у студії (задача 1.2.9, арх. 5.6): майстер студії не бачить чужих записів і клієнтів без записів до нього
 * (розмов ще немає — етап 2), а власник бачить усе. Policies модулів і скоупи VisibleToActor замінили правило v0.
 *
 * Студія: власниця Олена й майстриня Марія, обидві пн–пт 09:00–18:00. «Зараз» — понеділок 07.12.2026 08:00 за Києвом.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    Seed::bookingRules($this->tenant);
    foreach ([$this->owner['staff'], $this->master['staff']] as $staff) {
        Seed::weeklyTemplate($this->tenant, $staff, '2026-12-01', null, array_map(fn (int $d) => [$d, '09:00', '18:00', 'work'], [1, 2, 3, 4, 5]));
    }
    $this->service = Seed::service($this->tenant);
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);

    $this->ownersClient = Seed::client($this->tenant, '+380671110001');
    $this->mastersClient = Seed::client($this->tenant, '+380671110002');
    $this->sharedClient = Seed::client($this->tenant, '+380671110003');
    $this->ownersAppointment = visibilityAppointment($this, $this->ownersClient, $this->owner['staff'], '2026-12-08 10:00');
    $this->mastersAppointment = visibilityAppointment($this, $this->mastersClient, $this->master['staff'], '2026-12-08 10:00');
    $this->sharedOwners = visibilityAppointment($this, $this->sharedClient, $this->owner['staff'], '2026-12-09 10:00');
    $this->sharedMasters = visibilityAppointment($this, $this->sharedClient, $this->master['staff'], '2026-12-01 10:00', 'completed');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function visibilityAppointment(object $test, string $clientId, string $staffId, string $localStart, string $status = 'confirmed'): string
{
    $start = CarbonImmutable::parse($localStart, 'Europe/Kyiv');
    $row = Seed::appointment($test->tenant, $staffId, $clientId, $start->toIso8601String(), $start->addHour()->toIso8601String(), ['status' => $status]);
    Seed::db()->table('appointments')->insert($row);
    Seed::appointmentItem($test->tenant, $row['id'], $test->service);

    return $row['id'];
}

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function visibilityApi(object $test, string $token, string $method, string $uri, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

it('hides the appointments of other masters from a studio master', function () {
    $m = $this->masterToken;

    visibilityApi($this, $m, 'GET', 'appointments?from=2026-11-30&to=2026-12-13')->assertOk()
        ->assertJsonPath('data.*.id', [$this->sharedMasters, $this->mastersAppointment]);
    visibilityApi($this, $m, 'GET', "appointments?from=2026-11-30&to=2026-12-13&staff={$this->owner['staff']}")->assertForbidden();
    visibilityApi($this, $m, 'GET', "appointments/{$this->ownersAppointment}")->assertNotFound();
    visibilityApi($this, $m, 'PATCH', "appointments/{$this->ownersAppointment}", ['staff_note' => 'x'], ['If-Match' => '1'])->assertNotFound();
    visibilityApi($this, $m, 'POST', "appointments/{$this->ownersAppointment}/cancel")->assertNotFound();
    visibilityApi($this, $m, 'POST', "appointments/{$this->mastersAppointment}/reschedule", ['start' => '2026-12-08T12:00:00+02:00', 'staff_id' => $this->owner['staff']])->assertForbidden();
    visibilityApi($this, $m, 'POST', 'appointments', ['client_id' => $this->mastersClient, 'service_id' => $this->service, 'start' => '2026-12-10T10:00:00+02:00', 'staff_id' => $this->owner['staff']],
        ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
    visibilityApi($this, $m, 'GET', "calendar?from=2026-12-08&to=2026-12-08&staff={$this->owner['staff']}")->assertForbidden();
    visibilityApi($this, $m, 'GET', 'calendar?from=2026-12-08&to=2026-12-08')->assertOk()
        ->assertJsonCount(1, 'data.days.0.staff')
        ->assertJsonPath('data.days.0.staff.0.staff_id', $this->master['staff']);
    visibilityApi($this, $m, 'GET', "availability?service={$this->service}&from=2026-12-08&to=2026-12-08&staff=any")->assertForbidden();

    expect(Seed::db()->table('appointments')->where('id', $this->ownersAppointment)->value('status'))->toBe('confirmed');
});

it('hides the clients without appointments with the master, and their history with others', function () {
    $m = $this->masterToken;

    visibilityApi($this, $m, 'GET', 'clients')->assertOk()->assertJsonPath('data.*.id', collect([$this->mastersClient, $this->sharedClient])->sort()->values()->all());
    visibilityApi($this, $m, 'GET', "clients/{$this->ownersClient}")->assertNotFound();
    visibilityApi($this, $m, 'GET', "clients/{$this->ownersClient}/history")->assertNotFound();
    visibilityApi($this, $m, 'GET', 'clients?q=671110001')->assertOk()->assertJsonCount(0, 'data');
    visibilityApi($this, $m, 'GET', "clients/{$this->sharedClient}/history")->assertOk()->assertJsonPath('data.*.id', [$this->sharedMasters]);
});

it('shows everything to the owner', function () {
    $o = $this->ownerToken;

    visibilityApi($this, $o, 'GET', 'appointments?from=2026-11-30&to=2026-12-13')->assertOk()->assertJsonCount(4, 'data');
    visibilityApi($this, $o, 'GET', "appointments/{$this->mastersAppointment}")->assertOk();
    visibilityApi($this, $o, 'GET', 'calendar?from=2026-12-08&to=2026-12-08')->assertOk()->assertJsonCount(2, 'data.days.0.staff');
    visibilityApi($this, $o, 'GET', 'clients')->assertOk()->assertJsonCount(3, 'data');
    visibilityApi($this, $o, 'GET', "clients/{$this->mastersClient}/history")->assertOk()->assertJsonPath('data.*.id', [$this->mastersAppointment]);
    visibilityApi($this, $o, 'GET', "clients/{$this->sharedClient}/history")->assertOk()->assertJsonPath('data.*.id', [$this->sharedOwners, $this->sharedMasters]);
    visibilityApi($this, $o, 'GET', 'staff')->assertOk()->assertJsonCount(2, 'data');
    visibilityApi($this, $o, 'GET', "availability?service={$this->service}&from=2026-12-08&to=2026-12-08&staff=any")->assertOk();
});

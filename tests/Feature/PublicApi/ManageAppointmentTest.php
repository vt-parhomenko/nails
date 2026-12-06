<?php

use App\Modules\Booking\Support\ManageCode;
use App\Platform\Http\Middleware\ProtectSecretUrl;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Керування записом за посиланням /api/public/v1/b/{code} (задача 1.3.3; арх. 6.2, 6.6, 7.5, 11.5): запис за кодом,
 * скасування й перенесення клієнтом, вікна перенесення без самого запису, строк дії коду, ліміт проти перебору кодів і
 * заголовки секретної адреси. Сторінка /b/{code} — tests/Feature/PublicPages/ManagePageTest.php.
 *
 * Час — понеділок 2026-12-07 08:00 за Києвом (PublicApi::NOW); записи — на вівторок 2026-12-08.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->a = PublicApi::tenant();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** Запис через публічний API (як клієнт на сторінці) і код з manage_url. */
function manageBook(object $test, array $fixture, string $localStart = PublicApi::TUESDAY.' 10:00', array $overrides = []): string
{
    $response = $test->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$fixture['slug']}/bookings", PublicApi::booking($fixture, $localStart, $overrides))
        ->assertCreated();

    return Str::afterLast((string) $response->json('data.manage_url'), '/b/');
}

/**
 * Запис, вставлений напряму (будь-який час, без правил запису), з відомим кодом і позицією; повертає [id, код].
 *
 * @return array{string, string}
 */
function manageSeeded(array $fixture, string $localStart, array $attributes = []): array
{
    $code = ManageCode::generate();
    $start = CarbonImmutable::parse($localStart, PublicApi::TZ);
    $row = Seed::appointment($fixture['tenant'], $fixture['staff'], Seed::client($fixture['tenant']), $start->toIso8601String(), $start->addHour()->toIso8601String(), array_merge([
        'manage_code_hash' => ManageCode::hash($code),
        'manage_code_expires_at' => $start->addHour()->addDays(7)->toIso8601String(),
    ], $attributes));
    Seed::db()->table('appointments')->insert($row);
    Seed::appointmentItem($fixture['tenant'], $row['id'], $fixture['service'], ['name_snapshot' => 'Манікюр з покриттям']);

    return [$row['id'], $code];
}

function expectSecretUrlHeaders(TestResponse $response): void
{
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('public')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toBe(ProtectSecretUrl::ROBOTS)
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
}

/** @return list<string> */
function manageSlotTimes(TestResponse $response): array
{
    return array_map(
        fn (array $slot): string => CarbonImmutable::parse($slot['start'])->setTimezone(PublicApi::TZ)->format('H:i'),
        $response->assertOk()->json('data.slots'),
    );
}

it('shows the appointment by its code without the client data', function () {
    $code = manageBook($this, $this->a);

    $response = $this->getJson("/api/public/v1/b/{$code}")->assertOk();

    expect($response->json('data'))->toMatchArray([
        'status' => 'confirmed',
        'starts_at' => '2026-12-08T10:00:00+02:00',
        'ends_at' => '2026-12-08T11:00:00+02:00',
        'timezone' => PublicApi::TZ,
        'service' => ['id' => $this->a['service'], 'name' => 'Манікюр з покриттям'],
        'addons' => [],
        'staff' => ['id' => $this->a['staff'], 'display_name' => 'Олена'],
        'show_staff' => false,
        'total_duration_min' => 60,
        'total_price_amount' => 50000,
        'currency' => 'UAH',
        'can_cancel' => true,
        'can_reschedule' => true,
        'tenant' => ['name' => 'Олена Манікюр', 'booking_path' => "/{$this->a['slug']}/book"],
    ])
        ->and($response->json('data.contacts'))->toBe(['phone' => null, 'instagram' => null, 'viber' => null])
        // Ні імені, ні телефону клієнта, ні внутрішнього id запису.
        ->and(json_encode($response->json(), JSON_UNESCAPED_UNICODE))->not->toContain('Ірина')->not->toContain('671234567')
        ->not->toContain((string) Seed::db()->table('appointments')->value('id'));
    expectSecretUrlHeaders($response);
});

it('finds nothing by an unknown, malformed or expired code and for a suspended tenant', function () {
    $code = manageBook($this, $this->a);

    expectSecretUrlHeaders($this->getJson('/api/public/v1/b/'.Str::random(12))->assertNotFound());
    $this->getJson('/api/public/v1/b/'.substr($code, 0, 11))->assertNotFound();
    $this->getJson("/api/public/v1/b/{$code}x")->assertNotFound();
    // Код — з урахуванням регістру.
    $this->getJson('/api/public/v1/b/'.(strtolower($code) !== $code ? strtolower($code) : strtoupper($code)))->assertNotFound();

    // Діє до кінця візиту (вівторок 11:00) + 7 днів.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 10:59', PublicApi::TZ));
    $this->getJson("/api/public/v1/b/{$code}")->assertOk();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 11:00', PublicApi::TZ));
    expectSecretUrlHeaders($this->getJson("/api/public/v1/b/{$code}")->assertNotFound());
    $this->postJson("/api/public/v1/b/{$code}/cancel")->assertNotFound();

    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['status' => 'suspended']);
    $this->getJson("/api/public/v1/b/{$code}")->assertNotFound();
});

it('looks the code up only by its hash through a narrow SECURITY DEFINER function', function () {
    $code = manageBook($this, $this->a);
    $app = DB::connection('pgsql');
    $now = CarbonImmutable::now()->toIso8601String();

    // nails_app без контексту тенанта записів не бачить (RLS), а функція повертає лише id тенанта й запису.
    expect($app->table('appointments')->count())->toBe(0)
        ->and($app->select('select * from appointment_by_manage_code(?, ?)', [ManageCode::hash($code), $now]))->toEqual([(object) [
            'tenant_id' => $this->a['tenant'],
            'appointment_id' => Seed::db()->table('appointments')->value('id'),
        ]])
        // Відкритого коду в БД немає: за ним самим нічого не знайти.
        ->and($app->select('select * from appointment_by_manage_code(?, ?)', [$code, $now]))->toBe([])
        ->and(Seed::db()->table('appointments')->where('manage_code_hash', $code)->exists())->toBeFalse();
});

it('finds only the appointment of the code, never one of another tenant', function () {
    $b = PublicApi::tenant(['name' => 'Інша Студія']);
    $codeA = manageBook($this, $this->a);
    $codeB = manageBook($this, $b, PublicApi::TUESDAY.' 12:00', ['phone' => '067 765 43 21']);

    expect($this->getJson("/api/public/v1/b/{$codeA}")->assertOk()->json('data.tenant.name'))->toBe('Олена Манікюр')
        ->and($this->getJson("/api/public/v1/b/{$codeB}")->assertOk()->json('data.tenant.name'))->toBe('Інша Студія');

    $this->postJson("/api/public/v1/b/{$codeB}/cancel")->assertOk();
    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->value('status'))->toBe('confirmed');
});

it('lets the client cancel, frees the time and logs the client as the actor', function () {
    $code = manageBook($this, $this->a);
    $appointment = Seed::db()->table('appointments')->first();

    $response = $this->postJson("/api/public/v1/b/{$code}/cancel")->assertOk();

    expect($response->json('data'))->toMatchArray(['status' => 'cancelled', 'can_cancel' => false, 'can_reschedule' => false])
        ->and(Seed::db()->table('appointments')->where('id', $appointment->id)->first())
        ->status->toBe('cancelled')->cancelled_by->toBe('client_web')->cancel_reason->toBe('client_cancelled')
        ->and(Seed::db()->table('appointment_events')->where('appointment_id', $appointment->id)->where('event', 'cancelled')->first())
        ->actor_type->toBe('client_web')->actor_id->toBe($appointment->client_id)
        ->and(Seed::db()->table('action_log')->where('entity_id', $appointment->id)->where('operation', 'appointment.cancel')->value('actor_type'))->toBe('client_web');
    expectSecretUrlHeaders($response);

    // Час звільнився: інший клієнт записується на нього ж.
    $this->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$this->a['slug']}/bookings", PublicApi::booking($this->a, overrides: ['phone' => '067 765 43 21']))
        ->assertCreated();

    // Повтор — 422 з поточним статусом, нічого не пишеться.
    $this->postJson("/api/public/v1/b/{$code}/cancel")->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_status_transition')->assertJsonPath('appointment_status', 'cancelled');
    expect(Seed::db()->table('appointment_events')->where('appointment_id', $appointment->id)->where('event', 'cancelled')->count())->toBe(1);
});

it('lets the client change nothing once the visit has started', function () {
    $code = manageBook($this, $this->a);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::TUESDAY.' 10:00', PublicApi::TZ));

    expect($this->getJson("/api/public/v1/b/{$code}")->assertOk()->json('data'))
        ->toMatchArray(['status' => 'confirmed', 'can_cancel' => false, 'can_reschedule' => false]);

    $this->postJson("/api/public/v1/b/{$code}/cancel")->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_status_transition')
        ->assertJsonPath('detail', __('appointments.client_change_after_start'));
    $this->postJson("/api/public/v1/b/{$code}/reschedule", ['start' => '2026-12-09T10:00:00+02:00'])->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_status_transition');

    expect(Seed::db()->table('appointments')->value('status'))->toBe('confirmed');
});

it('shows reschedule windows without the own appointment (arch. 6.6)', function (array $others, array $expected) {
    $this->a = PublicApi::tenant([], ['compaction_enabled' => true, 'compaction_slots' => 3]);
    [, $code] = manageSeeded($this->a, PublicApi::TUESDAY.' 12:00');

    foreach ($others as $time) {
        manageSeeded($this->a, PublicApi::TUESDAY.' '.$time, ['manage_code_hash' => null, 'manage_code_expires_at' => null]);
    }

    $slots = $this->getJson("/api/public/v1/b/{$code}/slots?date=".PublicApi::TUESDAY);

    expect(manageSlotTimes($slots))->toBe($expected)
        ->and($slots->json('data'))->toMatchArray(['service_id' => $this->a['service'], 'staff_id' => $this->a['staff'], 'addon_ids' => []]);
    expectSecretUrlHeaders($slots);

    // Календар перенесення — з тих самих вікон.
    expect($this->getJson("/api/public/v1/b/{$code}/days?from=".PublicApi::MONDAY.'&to=2026-12-13')->assertOk()->json('data.days'))
        ->toContain(PublicApi::TUESDAY);
})->with([
    'own 12:00 and another 09:00' => [['09:00'], ['10:00', '11:00', '12:00']],
    'only own 12:00' => [[], ['09:00', '10:00', '11:00']],
]);

it('reschedules to a window computed without the own appointment', function () {
    $this->a = PublicApi::tenant([], ['compaction_enabled' => true, 'compaction_slots' => 3]);
    [$id, $code] = manageSeeded($this->a, PublicApi::TUESDAY.' 12:00');
    manageSeeded($this->a, PublicApi::TUESDAY.' 09:00', ['manage_code_hash' => null, 'manage_code_expires_at' => null]);

    // Без виключення 10:00 і 11:00 ущільнення не пропустило б (лишилася б діра до власного запису 12:00).
    $response = $this->postJson("/api/public/v1/b/{$code}/reschedule", ['start' => '2026-12-08T10:00:00+02:00'])->assertOk();

    expect($response->json('data'))->toMatchArray(['status' => 'confirmed', 'starts_at' => '2026-12-08T10:00:00+02:00', 'ends_at' => '2026-12-08T11:00:00+02:00'])
        ->and(Seed::db()->table('appointment_events')->where('appointment_id', $id)->where('event', 'rescheduled')->value('actor_type'))->toBe('client_web')
        // Посилання діє до нового кінця візиту + 7 днів.
        ->and(CarbonImmutable::parse((string) Seed::db()->table('appointments')->where('id', $id)->value('manage_code_expires_at'))->equalTo(CarbonImmutable::parse('2026-12-15 11:00', PublicApi::TZ)))->toBeTrue();
    expectSecretUrlHeaders($response);
});

it('sends a rescheduled appointment back to the master for confirmation in manual mode', function () {
    $this->a = PublicApi::tenant([], ['confirmation_mode' => 'manual']);
    $code = manageBook($this, $this->a);
    $id = (string) Seed::db()->table('appointments')->value('id');
    // Майстер підтвердив запис.
    Seed::db()->table('appointments')->where('id', $id)->update(['status' => 'confirmed', 'confirmed_at' => now()]);

    $this->postJson("/api/public/v1/b/{$code}/reschedule", ['start' => '2026-12-08T14:00:00+02:00'])->assertOk()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.starts_at', '2026-12-08T14:00:00+02:00');
});

it('answers 409 with alternatives for a taken or not offered time', function () {
    $this->a = PublicApi::tenant([], ['compaction_enabled' => true, 'compaction_slots' => 3]);
    [, $code] = manageSeeded($this->a, PublicApi::TUESDAY.' 12:00');
    manageSeeded($this->a, PublicApi::TUESDAY.' 09:00', ['manage_code_hash' => null, 'manage_code_expires_at' => null]);

    $taken = $this->postJson("/api/public/v1/b/{$code}/reschedule", ['start' => '2026-12-08T09:30:00+02:00'])->assertStatus(409)
        ->assertJsonPath('code', 'slot_taken');
    $notOffered = $this->postJson("/api/public/v1/b/{$code}/reschedule", ['start' => '2026-12-08T16:00:00+02:00'])->assertStatus(409)
        ->assertJsonPath('code', 'slot_not_offered');

    $times = fn (TestResponse $r): array => array_map(fn (array $a): string => CarbonImmutable::parse($a['start'])->setTimezone(PublicApi::TZ)->format('H:i'), $r->json('alternatives'));
    expect($times($taken))->toBe(['10:00', '11:00', '12:00'])
        ->and($times($notOffered))->toBe(['10:00', '11:00', '12:00']);
    expectSecretUrlHeaders($taken);
    // Нічого не змінилося.
    expect(Seed::db()->table('appointment_events')->where('event', 'rescheduled')->count())->toBe(0);
});

it('validates the new start', function () {
    $code = manageBook($this, $this->a);

    $this->postJson("/api/public/v1/b/{$code}/reschedule", [])->assertUnprocessable()->assertJsonValidationErrors('start');
    $this->postJson("/api/public/v1/b/{$code}/reschedule", ['start' => '2026-02-31T10:00:00+02:00'])->assertUnprocessable()->assertJsonValidationErrors('start');
    $this->getJson("/api/public/v1/b/{$code}/slots")->assertUnprocessable()->assertJsonValidationErrors('date');
    $this->getJson("/api/public/v1/b/{$code}/days?from=2026-12-07&to=2027-03-01")->assertUnprocessable()->assertJsonValidationErrors('to');
});

it('stops guessing codes at 30 requests a minute from one IP', function () {
    $code = manageBook($this, $this->a);

    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/public/v1/b/'.Str::random(12))->assertNotFound();
    }

    // Ліміт спільний для всіх адрес /b/{code}: і справжній код, і сторінка вже не відповідають.
    expectSecretUrlHeaders($this->getJson("/api/public/v1/b/{$code}")->assertTooManyRequests());
    $this->get("/b/{$code}")->assertTooManyRequests();

    // Інша IP-адреса — свій лічильник.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson("/api/public/v1/b/{$code}")->assertOk();
});

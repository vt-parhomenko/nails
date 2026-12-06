<?php

use App\Platform\Security\Turnstile\TurnstileVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * POST /api/public/v1/{slug}/bookings (задача 1.1.6, арх. 6.5, 7.5, 7.8, 7.9, 11.4): клієнт, згода, запис,
 * журнали, повторна перевірка вікна, 409 з альтернативами, Turnstile, чорний список, ізоляція тенантів.
 * Гонки паралельних запитів — BookingRaceTest, ідемпотентність — IdempotencyTest.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->a = PublicApi::tenant(['legal_name' => 'ФОП Олена Коваль']);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 */
function postBooking(object $test, string $slug, array $body, ?string $key = null): TestResponse
{
    return $test->withHeader('Idempotency-Key', $key ?? PublicApi::key())
        ->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14)')
        ->postJson("/api/public/v1/{$slug}/bookings", $body);
}

function countRows(string $table, string $tenantId): int
{
    return Seed::db()->table($table)->where('tenant_id', $tenantId)->count();
}

it('creates the client, the appointment, its journal entries and the consent in one go', function () {
    $response = postBooking($this, $this->a['slug'], PublicApi::booking($this->a))->assertCreated();

    $data = $response->json('data');
    expect($data)->toMatchArray([
        'status' => 'confirmed',
        'starts_at' => '2026-12-08T10:00:00+02:00',
        'ends_at' => '2026-12-08T11:00:00+02:00',
        'timezone' => 'Europe/Kyiv',
        'staff' => ['id' => $this->a['staff'], 'display_name' => 'Олена'],
        'service' => ['id' => $this->a['service'], 'name' => 'Манікюр з покриттям'],
        'total_duration_min' => 60,
        'total_price_amount' => 50000,
        'currency' => 'UAH',
        'telegram_link' => null,
    ])->and($data['manage_url'])->toMatch('#^https://example\.ua/b/[A-Za-z0-9]{12}$#');

    $code = substr($data['manage_url'], -12);
    $appointment = Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->sole();
    $client = Seed::db()->table('clients')->where('tenant_id', $this->a['tenant'])->sole();

    expect($appointment)->toMatchObject([
        'public_id' => $data['public_id'],
        'staff_id' => $this->a['staff'],
        'client_id' => $client->id,
        'status' => 'confirmed',
        'source' => 'web',
        'referral_src' => 'qr',
        'total_duration_min' => 60,
        'total_price_amount' => 50000,
        'client_name_snapshot' => 'Ірина',
        'client_phone_snapshot' => '+380671234567',
        'created_by_type' => 'client_web',
        'manage_code_hash' => hash('sha256', $code),
    ])->and($appointment->confirmed_at)->not->toBeNull()
        ->and(CarbonImmutable::parse($appointment->starts_at)->equalTo(CarbonImmutable::parse('2026-12-08 08:00', 'UTC')))->toBeTrue()
        ->and(CarbonImmutable::parse($appointment->manage_code_expires_at)->equalTo(CarbonImmutable::parse('2026-12-15 09:00', 'UTC')))->toBeTrue()
        ->and($client)->toMatchObject(['display_name' => 'Ірина', 'phone_e164' => '+380671234567', 'phone_source' => 'web_form', 'first_channel' => 'web'])
        ->and(Seed::db()->table('appointment_items')->where('appointment_id', $appointment->id)->sole())->toMatchObject([
            'service_id' => $this->a['service'], 'kind' => 'main', 'name_snapshot' => 'Манікюр з покриттям', 'duration_min' => 60, 'price_amount' => 50000,
        ])
        ->and(Seed::db()->table('appointment_events')->where('appointment_id', $appointment->id)->sole())->toMatchObject([
            'event' => 'created', 'actor_type' => 'client_web', 'actor_id' => $client->id,
        ])
        ->and(Seed::db()->table('action_log')->where('entity_id', $appointment->id)->sole())->toMatchObject([
            'tenant_id' => $this->a['tenant'], 'actor_type' => 'client_web', 'entity_type' => 'appointment', 'operation' => 'appointment.create', 'version_after' => 1,
        ])
        ->and(Seed::db()->table('tenants')->where('id', $this->a['tenant'])->value('calendar_version'))->toBe(1);

    // Згода — на відрендерений текст з реквізитами тенанта, з усіченим IP і хешем User-Agent.
    $consent = Seed::db()->table('client_consents')->where('tenant_id', $this->a['tenant'])->sole();
    $rendered = "Згода для ФОП Олена Коваль. Політика: https://example.ua/{$this->a['slug']}/privacy.\n";

    expect($consent)->toMatchObject([
        'client_id' => $client->id,
        'rendered_sha256' => hash('sha256', $rendered),
        'purpose' => 'booking_and_reminders',
        'source' => 'web',
        'ip_truncated' => '127.0.0.0',
        'user_agent_hash' => hash('sha256', 'Mozilla/5.0 (Linux; Android 14)'),
    ])->and(json_decode($consent->evidence, true))->toBe(['appointment_id' => $appointment->id])
        ->and($this->getJson("/api/public/v1/{$this->a['slug']}/consent")->assertOk()->json('data'))->toBe([
            'kind' => 'pd_consent',
            'version' => PublicApi::CONSENT_VERSION,
            'locale' => 'uk',
            'text' => $rendered,
            'sha256' => hash('sha256', $rendered),
            'privacy_url' => "https://example.ua/{$this->a['slug']}/privacy",
        ]);

    // Turnstile перевірено з IP клієнта, тим самим ключем ідемпотентності й тестовим секретом.
    Http::assertSent(fn (HttpRequest $request) => $request->url() === TurnstileVerifier::SITEVERIFY_URL
        && $request['secret'] === '1x0000000000000000000000000000000AA'
        && $request['response'] === PublicApi::TOKEN
        && $request['remoteip'] === '127.0.0.1'
        && is_string($request['idempotency_key']));
});

it('leaves the appointment pending when the master confirms bookings manually', function () {
    Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['confirmation_mode' => 'manual']);

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a))->assertCreated()->assertJsonPath('data.status', 'pending');

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->sole())->toMatchObject(['status' => 'pending', 'confirmed_at' => null]);
});

it('books the only bookable master without staff_id and accepts other offsets and phone formats', function () {
    $response = postBooking($this, $this->a['slug'], PublicApi::booking($this->a, overrides: [
        'staff_id' => null,
        'start' => '2026-12-08T08:00Z',
        'phone' => '+38 (067) 123-45-67',
        'name' => '  Анна-Марія   О\'Ніл ',
        'src' => 'unknown',
    ]));

    $response->assertCreated()->assertJsonPath('data.starts_at', '2026-12-08T10:00:00+02:00');

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->sole())->toMatchObject([
        'staff_id' => $this->a['staff'], 'client_name_snapshot' => 'Анна-Марія О\'Ніл', 'referral_src' => null, 'client_phone_snapshot' => '+380671234567',
    ]);
});

it('binds the booking to the existing client by phone without overwriting the name', function () {
    $client = Seed::client($this->a['tenant'], '+380671234567');

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, overrides: ['name' => 'Іра']))->assertCreated();

    expect(Seed::db()->table('clients')->where('tenant_id', $this->a['tenant'])->count())->toBe(1)
        ->and(Seed::db()->table('clients')->where('id', $client)->value('display_name'))->toBe('Ірина')
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->sole())->toMatchObject(['client_id' => $client, 'client_name_snapshot' => 'Іра']);
});

it('answers 409 slot_taken with the three nearest windows and writes nothing', function () {
    $client = Seed::client($this->a['tenant'], '+380509998877');
    $start = CarbonImmutable::parse(PublicApi::TUESDAY.' 10:00', PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment($this->a['tenant'], $this->a['staff'], $client, $start->toIso8601String(), $start->addHour()->toIso8601String()));

    $response = postBooking($this, $this->a['slug'], PublicApi::booking($this->a))
        ->assertConflict()
        ->assertHeader('Content-Type', 'application/problem+json');

    expect($response->json())->toMatchArray([
        'status' => 409,
        'code' => 'slot_taken',
        'title' => __('problems.slot_taken'),
        'detail' => __('booking.slot_taken_detail'),
        'alternatives' => [
            ['start' => '2026-12-08T09:00:00+02:00', 'end' => '2026-12-08T10:00:00+02:00', 'staff_id' => $this->a['staff']],
            ['start' => '2026-12-08T11:00:00+02:00', 'end' => '2026-12-08T12:00:00+02:00', 'staff_id' => $this->a['staff']],
            ['start' => '2026-12-08T12:00:00+02:00', 'end' => '2026-12-08T13:00:00+02:00', 'staff_id' => $this->a['staff']],
        ],
    ]);

    expect(countRows('appointments', $this->a['tenant']))->toBe(1)
        ->and(countRows('clients', $this->a['tenant']))->toBe(1)
        ->and(countRows('client_consents', $this->a['tenant']))->toBe(0)
        ->and(countRows('idempotency_keys', $this->a['tenant']))->toBe(0)
        ->and(Seed::db()->table('tenants')->where('id', $this->a['tenant'])->value('calendar_version'))->toBe(0);
});

it('answers 409 slot_not_offered for a free time that is not offered: off-grid, in the past, on a day off or beyond the horizon', function (string $localStart) {
    // Ніхто цей час не займав, тож не slot_taken («щойно зайняли»), а окремий код із доступними вікнами.
    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, $localStart))
        ->assertConflict()
        ->assertJsonPath('code', 'slot_not_offered')
        ->assertJsonPath('title', __('problems.slot_not_offered'))
        ->assertJsonPath('detail', __('booking.slot_not_offered_detail'));

    expect(countRows('appointments', $this->a['tenant']))->toBe(0);
})->with(['2026-12-08 10:07', '2026-12-07 07:00', '2026-12-12 10:00', '2027-03-01 10:00']);

it('offers alternatives on later days when the chosen day is full', function () {
    $client = Seed::client($this->a['tenant']);
    $start = CarbonImmutable::parse(PublicApi::TUESDAY.' 09:00', PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment($this->a['tenant'], $this->a['staff'], $client, $start->toIso8601String(), $start->addHours(9)->toIso8601String()));

    $response = postBooking($this, $this->a['slug'], PublicApi::booking($this->a, PublicApi::TUESDAY.' 17:00'))->assertConflict();

    expect(array_column($response->json('alternatives'), 'start'))->toBe([
        '2026-12-09T09:00:00+02:00', '2026-12-09T10:00:00+02:00', '2026-12-09T11:00:00+02:00',
    ]);
});

it('rejects invalid input with field errors', function (array $overrides, string $field) {
    $response = postBooking($this, $this->a['slug'], PublicApi::booking($this->a, overrides: $overrides))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed');

    expect(array_keys($response->json('errors')))->toContain($field)
        ->and(countRows('appointments', $this->a['tenant']) + countRows('clients', $this->a['tenant']))->toBe(0);
    Http::assertNothingSent();
})->with([
    'landline phone' => [['phone' => '044 123 45 67'], 'phone'],
    'foreign phone' => [['phone' => '+48 512 345 678'], 'phone'],
    'digits in name' => [['name' => 'Ірина2'], 'name'],
    'one letter' => [['name' => 'І'], 'name'],
    'no offset' => [['start' => '2026-12-08T10:00:00'], 'start'],
    'impossible date' => [['start' => '2026-02-31T10:00:00+02:00'], 'start'],
    'no consent' => [['consent' => null], 'consent'],
    'addon not a uuid' => [['addon_ids' => ['manicure']], 'addon_ids.0'],
    'too many addons' => [['addon_ids' => array_map(fn (int $i) => sprintf('0193a4a0-0000-7000-8000-%012d', $i), range(1, 11))], 'addon_ids'],
    'no turnstile token' => [['turnstile_token' => ''], 'turnstile_token'],
    'service not uuid' => [['service_id' => 'manicure'], 'service_id'],
]);

it('rejects an outdated consent version and a tenant without a published consent text', function () {
    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, overrides: ['consent' => ['document_version' => '2025-01-01']]))
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['consent.document_version' => [__('booking.consent_outdated')]]);

    PublicApi::consent('2026-12-07', "Нова версія для {{tenant_legal_name}}.\n");

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('consent.document_version');

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, overrides: ['consent' => ['document_version' => '2026-12-07']]))
        ->assertCreated();

    expect(Seed::db()->table('client_consents')->value('rendered_sha256'))->toBe(hash('sha256', "Нова версія для ФОП Олена Коваль.\n"));
});

it('rejects a service of another tenant, an offline service and a master who does not take online bookings', function () {
    $b = PublicApi::tenant();
    config(['api.public.bookings_per_window' => 10]);

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, overrides: ['service_id' => $b['service']]))
        ->assertUnprocessable()->assertJsonValidationErrors('service_id');
    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, overrides: ['staff_id' => $b['staff']]))
        ->assertUnprocessable()->assertJsonValidationErrors('staff_id');

    Seed::db()->table('services')->where('id', $this->a['service'])->update(['is_bookable_online' => false]);
    postBooking($this, $this->a['slug'], PublicApi::booking($this->a))->assertUnprocessable()->assertJsonValidationErrors('service_id');

    expect(countRows('appointments', $this->a['tenant']) + countRows('appointments', $b['tenant']))->toBe(0);
});

it('keeps the tenants apart: the same phone becomes a separate client of each tenant', function () {
    $b = PublicApi::tenant();

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a))->assertCreated();
    postBooking($this, $b['slug'], PublicApi::booking($b))->assertCreated();

    $clientA = Seed::db()->table('clients')->where('tenant_id', $this->a['tenant'])->sole();
    $clientB = Seed::db()->table('clients')->where('tenant_id', $b['tenant'])->sole();

    expect($clientA->id)->not->toBe($clientB->id)
        ->and(Seed::db()->table('appointments')->where('tenant_id', $b['tenant'])->sole()->client_id)->toBe($clientB->id)
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->sole()->staff_id)->toBe($this->a['staff']);
});

it('answers contact_master to a blocked client and keeps the audit entry after the rollback', function () {
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->update(['contacts' => json_encode([
        'phone_public' => '+380671112233', 'instagram_username' => 'olena.nails',
    ])]);
    $client = Seed::client($this->a['tenant'], '+380671234567');
    Seed::db()->table('clients')->where('id', $client)->update(['blocked_at' => now(), 'blocked_reason' => 'неявки']);

    $response = postBooking($this, $this->a['slug'], PublicApi::booking($this->a))->assertUnprocessable();

    expect($response->json())->toMatchArray([
        'code' => 'contact_master',
        'detail' => __('booking.contact_master_detail'),
        'contacts' => [
            'phone' => '+380671112233',
            'instagram' => ['username' => 'olena.nails', 'url' => 'https://instagram.com/olena.nails'],
            'viber' => null,
        ],
    ])->and(json_encode($response->json()))->not->toContain('неявки');

    $audit = Seed::db()->table('action_log')->where('tenant_id', $this->a['tenant'])->sole();

    expect($audit)->toMatchObject([
        'actor_type' => 'client_web', 'actor_id' => $client, 'entity_type' => 'client', 'entity_id' => $client, 'operation' => 'booking.rejected_blocked_client',
    ])->and(countRows('appointments', $this->a['tenant']))->toBe(0)
        ->and(countRows('client_consents', $this->a['tenant']))->toBe(0)
        ->and(countRows('idempotency_keys', $this->a['tenant']))->toBe(0);
});

it('rejects a failed Turnstile check as a field error and an unreachable siteverify as 503', function () {
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake([TurnstileVerifier::SITEVERIFY_URL => Http::sequence()
        ->push(['success' => false, 'error-codes' => ['invalid-input-response']])
        ->push(['error' => 'oops'], 500)]);

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a))
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['turnstile_token' => [__('booking.turnstile_failed')]]);

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a))
        ->assertServiceUnavailable()
        ->assertJsonPath('code', 'service_unavailable')
        ->assertHeader('Retry-After', '30');

    expect(countRows('appointments', $this->a['tenant']) + countRows('clients', $this->a['tenant']))->toBe(0);
});

it('answers 404 for an unknown slug before checking anything else', function () {
    postBooking($this, 'nobody-here', PublicApi::booking($this->a))->assertNotFound()->assertJsonPath('code', 'not_found');

    Http::assertNothingSent();
});

it('limits bookings per IP', function () {
    config(['api.public.bookings_per_window' => 2]);

    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, PublicApi::TUESDAY.' 10:00'))->assertCreated();
    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, PublicApi::TUESDAY.' 10:00'))->assertConflict();
    postBooking($this, $this->a['slug'], PublicApi::booking($this->a, PublicApi::TUESDAY.' 12:00'))
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'too_many_requests');
});

<?php

use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Ущільнення вікон через публічний API (ТЗ «Нюанси щодо запису»; арх. 6.2, 6.6; задача 1.2.4): клієнт бачить лише
 * N вікон, найближчих до наявних записів, і сервер перевіряє це під lock; майстер бачить усе з прапорцем
 * recommended; параметри ущільнення — у загальних правилах і в періодах дат.
 *
 * Базові умови арх. 6.6: день 9:00–18:00 (вівторок 08.12.2026), послуга 60 хв, без буферів, вікна впритул,
 * ущільнення увімкнено, N = 3. Записи клієнтів створюються через POST /bookings.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->a = PublicApi::tenant(rules: ['compaction_enabled' => true, 'compaction_slots' => 3]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * Вікна дня для клієнта в локальному часі.
 *
 * @return list<string>
 */
function clientWindows(object $test, string $date = PublicApi::TUESDAY): array
{
    $slots = $test->getJson("/api/public/v1/{$test->a['slug']}/availability/slots?".http_build_query([
        'service' => $test->a['service'], 'date' => $date,
    ]))->assertOk()->json('data.slots');

    return array_map(fn (array $slot) => CarbonImmutable::parse($slot['start'])->setTimezone(PublicApi::TZ)->format('H:i'), $slots);
}

/**
 * Запис клієнта через POST /bookings на локальний час вівторка; кожен — з новим номером телефону.
 */
function clientBooks(object $test, string $time): TestResponse
{
    static $phone = 1_000_000;
    $phone++;

    return $test->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$test->a['slug']}/bookings", PublicApi::booking($test->a, PublicApi::TUESDAY." {$time}", ['phone' => "067{$phone}"]));
}

/**
 * Запис, який майстер поставив сам (у застосунку): не через клієнтський API.
 */
function masterBooks(object $test, string $time): void
{
    $start = CarbonImmutable::parse(PublicApi::TUESDAY." {$time}", PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment(
        $test->a['tenant'], $test->a['staff'], Seed::client($test->a['tenant']), $start->toIso8601String(), $start->addHour()->toIso8601String(),
        ['source' => 'staff_app', 'created_by_type' => 'staff'],
    ));
    // Майстер змінює календар так само, як будь-яка зміна: нова версія календаря.
    Seed::db()->table('tenants')->where('id', $test->a['tenant'])->increment('calendar_version');
}

/** Токен власника, якому належить майстер фікстури (той самий запис staff). */
function compactionOwnerToken(object $test): string
{
    $user = Seed::user();
    Seed::membership($test->a['tenant'], $user, $test->a['staff']);

    return MasterApi::token($user, $test->a['tenant']);
}

it('follows the example of the specification: 9, 10, 11 → booking at 10 → 9, 11, 12 → booking at 9 → 11, 12, 13', function () {
    expect(clientWindows($this))->toBe(['09:00', '10:00', '11:00']);

    clientBooks($this, '10:00')->assertCreated();
    expect(clientWindows($this))->toBe(['09:00', '11:00', '12:00']);

    clientBooks($this, '09:00')->assertCreated();
    expect(clientWindows($this))->toBe(['11:00', '12:00', '13:00']);
});

it('returns the windows of the cases of arch 6.6', function (array $clientBookings, bool $masterAt15, bool $compaction, array $expected) {
    if (! $compaction) {
        Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['compaction_enabled' => false]);
    }

    foreach ($clientBookings as $time) {
        clientBooks($this, $time)->assertCreated();
    }

    if ($masterAt15) {
        masterBooks($this, '15:00');
    }

    expect(clientWindows($this))->toBe($expected);
})->with([
    'case 1: empty day' => [[], false, true, ['09:00', '10:00', '11:00']],
    'case 2: 10:00' => [['10:00'], false, true, ['09:00', '11:00', '12:00']],
    'case 3: 09:00, 10:00' => [['09:00', '10:00'], false, true, ['11:00', '12:00', '13:00']],
    'case 4: 09:00, 10:00, 11:00' => [['09:00', '10:00', '11:00'], false, true, ['12:00', '13:00', '14:00']],
    'case 5: + the master booked 15:00' => [['09:00', '10:00', '11:00'], true, true, ['12:00', '14:00', '16:00']],
    'case 6: as 5, compaction off' => [['09:00', '10:00', '11:00'], true, false, ['12:00', '13:00', '14:00', '16:00', '17:00']],
]);

it('shows the master every window and marks those the clients see (case 7 of arch 6.6)', function () {
    foreach (['09:00', '10:00', '11:00'] as $time) {
        clientBooks($this, $time)->assertCreated();
    }
    masterBooks($this, '15:00');

    $slots = $this->withToken(compactionOwnerToken($this))->getJson('/api/v1/availability?'.http_build_query([
        'service' => $this->a['service'], 'from' => PublicApi::TUESDAY, 'to' => PublicApi::TUESDAY,
    ]))->assertOk()->json('data.days.0.slots');

    $marked = [];
    foreach ($slots as $slot) {
        $marked[CarbonImmutable::parse($slot['start'])->setTimezone(PublicApi::TZ)->format('H:i')] = $slot['recommended'];
    }

    expect($marked)->toBe(['12:00' => true, '13:00' => false, '14:00' => true, '16:00' => true, '17:00' => false]);
});

it('checks compaction on the server: a free time the client is not offered is refused with 409 slot_not_offered', function () {
    // Порожній день: клієнт бачить 9, 10, 11; 15:00 вільне, але не пропонується (інакше графік розірветься). Його ніхто
    // не займав, тож це не slot_taken («щойно зайняли»), а окремий код із тими самими альтернативами.
    $response = clientBooks($this, '15:00')->assertConflict()
        ->assertJsonPath('code', 'slot_not_offered')
        ->assertJsonPath('detail', 'На цей час онлайн-запис недоступний. Оберіть одне з доступних вікон.');

    expect(array_column($response->json('alternatives'), 'start'))->toBe([
        '2026-12-08T09:00:00+02:00', '2026-12-08T10:00:00+02:00', '2026-12-08T11:00:00+02:00',
    ])->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(0);

    clientBooks($this, '11:00')->assertCreated();
});

it('keeps slot_taken for a time that overlaps another appointment, and slot_not_offered for the minimum lead time', function () {
    clientBooks($this, '10:00')->assertCreated();

    // 10:00 і 10:30 перетинають щойно створений запис — їх справді зайняли.
    foreach (['10:00', '10:30'] as $time) {
        $taken = clientBooks($this, $time)->assertConflict()->assertJsonPath('code', 'slot_taken');
        expect(array_column($taken->json('alternatives'), 'start'))
            ->toBe(['2026-12-08T09:00:00+02:00', '2026-12-08T11:00:00+02:00', '2026-12-08T12:00:00+02:00']);
    }

    // Мінімальний час до запису: 09:00 вільне, але вже надто близько — не пропонується.
    Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['min_lead_minutes' => 120]);
    Seed::db()->table('tenants')->where('id', $this->a['tenant'])->increment('calendar_version');
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::TUESDAY.' 07:30', PublicApi::TZ));

    clientBooks($this, '09:00')->assertConflict()->assertJsonPath('code', 'slot_not_offered');
});

it('takes the compaction settings from the general rules and from date periods set through the master API', function () {
    $token = compactionOwnerToken($this);

    // Загальні правила: N = 2. Період на середу: ущільнення вимкнено. Період на четвер: N = 4.
    $this->withToken($token)->putJson('/api/v1/booking-rules', [
        'min_lead_minutes' => 0, 'horizon_days' => 60, 'slot_step_minutes' => null, 'default_buffer_before_min' => 0,
        'default_buffer_after_min' => 0, 'compaction_enabled' => true, 'compaction_slots' => 2, 'confirmation_mode' => 'auto',
        'allow_any_staff' => false, 'reminders_enabled' => true, 'reminder_time' => '18:00',
    ])->assertOk();
    $this->withToken($token)->postJson('/api/v1/booking-rules/periods', ['date_from' => '2026-12-09', 'date_to' => '2026-12-09', 'compaction_enabled' => false])->assertCreated();
    $this->withToken($token)->postJson('/api/v1/booking-rules/periods', ['date_from' => '2026-12-10', 'compaction_slots' => 4])->assertCreated();

    expect(clientWindows($this, PublicApi::TUESDAY))->toBe(['09:00', '10:00'])
        ->and(clientWindows($this, '2026-12-09'))->toHaveCount(9)
        ->and(clientWindows($this, '2026-12-10'))->toBe(['09:00', '10:00', '11:00', '12:00'])
        ->and(clientWindows($this, '2026-12-11'))->toBe(['09:00', '10:00', '11:00', '12:00']);
});

it('counts a break as working time: break 13-14 and a booking at 12 → 10, 11, 14', function () {
    Seed::db()->table('schedule_template_intervals')->insert([
        'tenant_id' => $this->a['tenant'],
        'template_id' => Seed::db()->table('schedule_templates')->where('staff_id', $this->a['staff'])->value('id'),
        'weekday' => 2, 'start_time' => '13:00', 'end_time' => '14:00', 'kind' => 'break',
    ]);

    // Порожній день клієнту запропонував би лише 9, 10, 11, тож запис на 12:00 ставить майстер.
    masterBooks($this, '12:00');

    expect(clientWindows($this))->toBe(['10:00', '11:00', '14:00']);
});

it('applies compaction after the minimum lead time: now 10:20, 120 minutes → 13, 14, 15', function () {
    Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['min_lead_minutes' => 120]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::TUESDAY.' 10:20', PublicApi::TZ));

    expect(clientWindows($this))->toBe(['13:00', '14:00', '15:00']);
});

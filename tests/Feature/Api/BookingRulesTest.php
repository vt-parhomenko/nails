<?php

use App\Platform\EdgeCache\PurgeEdgeCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Правила запису (задача 1.2.3, арх. 4.4, 6.1, 7.4): GET/PUT /booking-rules (загальні правила) і
 * GET/POST/PATCH/DELETE /booking-rules/periods — успадкування NULL, неперетин періодів, If-Match, права в студії,
 * ізоляція тенантів, журнал, calendar_version, BookingRulesChanged → purge; правила дати доходять до вікон
 * і статусу запису.
 *
 * «Зараз» — пн 07.12.2026 08:00 за Києвом. Студія: майстриня «Олена» (шаблон пн–пт 09:00–18:00, приймає онлайн-запис),
 * власниця й майстриня «Ірина». Загальні правила (Seed): без мінімального часу, горизонт 60 днів, вікна впритул,
 * без перерв, без ущільнення, підтвердження auto, нагадування о 18:00.
 */

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();

    $this->fixture = PublicApi::tenant(['mode' => 'studio']);
    $this->owner = MasterApi::member('owner', tenantId: $this->fixture['tenant'], name: 'Власниця');
    $this->master = MasterApi::member('master', tenantId: $this->fixture['tenant'], name: 'Ірина');
    $this->token = MasterApi::token($this->owner['user'], $this->fixture['tenant']);
    $this->masterToken = MasterApi::token($this->master['user'], $this->fixture['tenant']);
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function rulesApi(object $test, string $method, string $uri, array $body = [], array $headers = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->json($method, '/api/v1/'.$uri, $body, $headers);
}

/**
 * Тіло PUT /booking-rules: загальні правила фікстури з перевизначеннями.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function defaultRulesBody(array $overrides = []): array
{
    return array_replace([
        'min_lead_minutes' => 0,
        'horizon_days' => 60,
        'slot_step_minutes' => null,
        'default_buffer_before_min' => 0,
        'default_buffer_after_min' => 0,
        'compaction_enabled' => false,
        'compaction_slots' => 3,
        'confirmation_mode' => 'auto',
        'allow_any_staff' => false,
        'reminders_enabled' => true,
        'reminder_time' => '18:00',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $body
 */
function createPeriod(object $test, array $body, ?string $token = null): TestResponse
{
    return rulesApi($test, 'POST', 'booking-rules/periods', $body, token: $token);
}

/**
 * @return list<string> HH:MM вікон сторінки запису на дату
 */
function rulesSlotTimes(object $test, string $date): array
{
    $response = $test->getJson("/api/public/v1/{$test->fixture['slug']}/availability/slots?".http_build_query([
        'service' => $test->fixture['service'], 'staff' => $test->fixture['staff'], 'date' => $date,
    ]))->assertOk();

    return array_map(fn (array $slot) => substr($slot['start'], 11, 5), $response->json('data.slots'));
}

function rulesCalendarVersion(string $tenantId): int
{
    return (int) Seed::db()->table('tenants')->where('id', $tenantId)->value('calendar_version');
}

function bookAtRules(object $test, string $localStart, string $phone): TestResponse
{
    return $test->postJson("/api/public/v1/{$test->fixture['slug']}/bookings", PublicApi::booking($test->fixture, $localStart, ['phone' => $phone]), [
        'Idempotency-Key' => PublicApi::key(),
    ]);
}

describe('default rules', function () {
    it('shows the default rules to every member', function () {
        foreach ([$this->token, $this->masterToken] as $token) {
            rulesApi($this, 'GET', 'booking-rules', token: $token)
                ->assertOk()
                ->assertExactJson(['data' => [...defaultRulesBody(), 'version' => 1]]);
        }
    });

    it('replaces the default rules, logs the change, bumps calendar_version and purges the booking page', function () {
        rulesApi($this, 'PUT', 'booking-rules', defaultRulesBody(['confirmation_mode' => 'manual', 'slot_step_minutes' => 30, 'reminder_time' => '19:30']))
            ->assertOk()
            ->assertJsonPath('data.confirmation_mode', 'manual')
            ->assertJsonPath('data.slot_step_minutes', 30)
            ->assertJsonPath('data.reminder_time', '19:30')
            ->assertJsonPath('data.version', 2);

        $log = Seed::db()->table('action_log')->sole();
        expect($log)
            ->operation->toBe('booking_rules.update')
            ->entity_type->toBe('booking_rules')
            ->actor_id->toBe($this->owner['staff'])
            ->version_after->toBe(2)
            ->and(json_decode($log->before, true))->toEqual(['slot_step_minutes' => null, 'confirmation_mode' => 'auto', 'reminder_time' => '18:00'])
            ->and(json_decode($log->after, true))->toEqual(['slot_step_minutes' => 30, 'confirmation_mode' => 'manual', 'reminder_time' => '19:30'])
            ->and(rulesCalendarVersion($this->fixture['tenant']))->toBe(1);

        Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => $job->urls === [
            "https://example.ua/{$this->fixture['slug']}/book",
            "https://example.ua/{$this->fixture['slug']}/tg",
        ]);

        // Нові правила одразу діють: крок 30 хв і запис, що чекає підтвердження.
        expect(rulesSlotTimes($this, PublicApi::TUESDAY))->toHaveCount(17)->toContain('09:30');
        bookAtRules($this, PublicApi::TUESDAY.' 10:30', '0671111111')->assertCreated()->assertJsonPath('data.status', 'pending');
    });

    it('writes nothing when the rules do not change', function () {
        rulesApi($this, 'PUT', 'booking-rules', defaultRulesBody())->assertOk()->assertJsonPath('data.version', 1);

        expect(Seed::db()->table('action_log')->count())->toBe(0)
            ->and(rulesCalendarVersion($this->fixture['tenant']))->toBe(0);
        Queue::assertNotPushed(PurgeEdgeCache::class);
    });

    it('rejects incomplete or out of range default rules', function (array $body, string $field) {
        rulesApi($this, 'PUT', 'booking-rules', $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors([$field]);
    })->with([
        'no horizon' => [fn () => array_diff_key(defaultRulesBody(), ['horizon_days' => true]), 'horizon_days'],
        'no slot step key' => [fn () => array_diff_key(defaultRulesBody(), ['slot_step_minutes' => true]), 'slot_step_minutes'],
        'empty minimum lead time' => [fn () => defaultRulesBody(['min_lead_minutes' => null]), 'min_lead_minutes'],
        'horizon 0' => [fn () => defaultRulesBody(['horizon_days' => 0]), 'horizon_days'],
        'horizon over a year' => [fn () => defaultRulesBody(['horizon_days' => 366]), 'horizon_days'],
        'slot step 3' => [fn () => defaultRulesBody(['slot_step_minutes' => 3]), 'slot_step_minutes'],
        'negative buffer' => [fn () => defaultRulesBody(['default_buffer_after_min' => -5]), 'default_buffer_after_min'],
        'no compaction slots' => [fn () => defaultRulesBody(['compaction_slots' => 0]), 'compaction_slots'],
        'unknown confirmation' => [fn () => defaultRulesBody(['confirmation_mode' => 'maybe']), 'confirmation_mode'],
        'reminder with seconds' => [fn () => defaultRulesBody(['reminder_time' => '18:00:00']), 'reminder_time'],
    ]);

    it('lets only the owner change the rules', function () {
        rulesApi($this, 'PUT', 'booking-rules', defaultRulesBody(['horizon_days' => 30]), token: $this->masterToken)
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');

        expect((int) Seed::db()->table('booking_rules')->value('horizon_days'))->toBe(60);
    });
});

describe('periods', function () {
    it('creates a period that overrides only the given rules', function () {
        createPeriod($this, ['date_from' => '2026-12-24', 'date_to' => '2026-12-31', 'horizon_days' => 7, 'confirmation_mode' => 'manual'])
            ->assertCreated()
            ->assertJsonPath('data.date_from', '2026-12-24')
            ->assertJsonPath('data.date_to', '2026-12-31')
            ->assertJsonPath('data.horizon_days', 7)
            ->assertJsonPath('data.confirmation_mode', 'manual')
            ->assertJsonPath('data.min_lead_minutes', null)
            ->assertJsonPath('data.compaction_enabled', null)
            ->assertJsonPath('data.version', 1);

        rulesApi($this, 'GET', 'booking-rules/periods', token: $this->masterToken)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.date_from', '2026-12-24');

        $log = Seed::db()->table('action_log')->sole();
        expect($log->operation)->toBe('booking_rules_period.create')
            ->and(json_decode($log->after, true))->toMatchArray(['date_from' => '2026-12-24', 'horizon_days' => 7, 'min_lead_minutes' => null])
            ->and(rulesCalendarVersion($this->fixture['tenant']))->toBe(1);
        Queue::assertPushed(PurgeEdgeCache::class);
    });

    it('keeps periods from overlapping, including open-ended ones, but allows adjacent ones', function () {
        createPeriod($this, ['date_from' => '2026-12-24', 'date_to' => '2026-12-31', 'horizon_days' => 7])->assertCreated();

        createPeriod($this, ['date_from' => '2026-12-30', 'date_to' => '2027-01-05', 'min_lead_minutes' => 60])
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_from.0', 'Період перетинається з іншим періодом правил (24.12.2026 — 31.12.2026).');
        createPeriod($this, ['date_from' => '2026-12-10', 'min_lead_minutes' => 60])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from']);

        createPeriod($this, ['date_from' => '2027-01-01', 'min_lead_minutes' => 60])->assertCreated();
        createPeriod($this, ['date_from' => '2026-12-10', 'date_to' => '2026-12-23', 'min_lead_minutes' => 30])->assertCreated();
        createPeriod($this, ['date_from' => '2027-03-01', 'date_to' => '2027-03-02', 'min_lead_minutes' => 30])
            ->assertUnprocessable()
            ->assertJsonPath('errors.date_from.0', 'Період перетинається з іншим періодом правил (01.01.2027 — без кінця).');

        rulesApi($this, 'GET', 'booking-rules/periods')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.date_from', '2026-12-10')
            ->assertJsonPath('data.2.date_to', null);
    });

    it('rejects periods that break the rules', function (array $body, string $field) {
        createPeriod($this, $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);

        expect(Seed::db()->table('booking_rules')->whereNotNull('date_from')->count())->toBe(0);
    })->with([
        'no start' => [['horizon_days' => 7], 'date_from'],
        'start in the past' => [['date_from' => '2026-12-06', 'horizon_days' => 7], 'date_from'],
        'end before start' => [['date_from' => '2026-12-24', 'date_to' => '2026-12-20', 'horizon_days' => 7], 'date_to'],
        'no rules at all' => [['date_from' => '2026-12-24', 'date_to' => '2026-12-31'], 'rules'],
        'only empty rules' => [['date_from' => '2026-12-24', 'horizon_days' => null, 'min_lead_minutes' => null], 'rules'],
        'reminders in a period' => [['date_from' => '2026-12-24', 'horizon_days' => 7, 'reminders_enabled' => false], 'reminders_enabled'],
        'negative lead time' => [['date_from' => '2026-12-24', 'min_lead_minutes' => -1], 'min_lead_minutes'],
    ]);

    it('changes a period with If-Match, back to inheriting a rule with null', function () {
        $id = createPeriod($this, ['date_from' => '2026-12-24', 'date_to' => '2026-12-31', 'horizon_days' => 7, 'confirmation_mode' => 'manual'])->json('data.id');

        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['horizon_days' => 5])->assertStatus(428);
        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['horizon_days' => 5], ['If-Match' => '3'])->assertStatus(412)->assertJsonPath('code', 'version_mismatch');

        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['confirmation_mode' => null, 'min_lead_minutes' => 60, 'date_to' => null], ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.confirmation_mode', null)
            ->assertJsonPath('data.min_lead_minutes', 60)
            ->assertJsonPath('data.horizon_days', 7)
            ->assertJsonPath('data.date_to', null)
            ->assertJsonPath('data.version', 2);

        $log = Seed::db()->table('action_log')->where('operation', 'booking_rules_period.update')->sole();
        expect(json_decode($log->before, true))->toEqual(['date_to' => '2026-12-31', 'min_lead_minutes' => null, 'confirmation_mode' => 'manual'])
            ->and(json_decode($log->after, true))->toEqual(['date_to' => null, 'min_lead_minutes' => 60, 'confirmation_mode' => null]);

        // Без жодного правила період не лишається.
        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['min_lead_minutes' => null, 'horizon_days' => null], ['If-Match' => '2'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rules']);
        // Без змін — та сама версія.
        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['horizon_days' => 7], ['If-Match' => '2'])->assertOk()->assertJsonPath('data.version', 2);
    });

    it('refuses a change that makes periods overlap', function () {
        createPeriod($this, ['date_from' => '2027-01-10', 'date_to' => '2027-01-20', 'min_lead_minutes' => 60])->assertCreated();
        $id = createPeriod($this, ['date_from' => '2026-12-24', 'date_to' => '2026-12-31', 'horizon_days' => 7])->json('data.id');

        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['date_to' => '2027-01-15'], ['If-Match' => '1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from']);
        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['date_to' => '2027-01-09'], ['If-Match' => '1'])->assertOk();
    });

    it('deletes a period and returns its dates to the default rules', function () {
        $id = createPeriod($this, ['date_from' => PublicApi::TUESDAY, 'date_to' => PublicApi::TUESDAY, 'slot_step_minutes' => 30])->json('data.id');
        expect(rulesSlotTimes($this, PublicApi::TUESDAY))->toHaveCount(17);

        rulesApi($this, 'DELETE', "booking-rules/periods/{$id}")->assertNoContent();
        rulesApi($this, 'DELETE', "booking-rules/periods/{$id}")->assertNotFound();

        expect(rulesSlotTimes($this, PublicApi::TUESDAY))->toHaveCount(9)
            ->and(json_decode(Seed::db()->table('action_log')->where('operation', 'booking_rules_period.delete')->sole()->before, true))
            ->toMatchArray(['date_from' => PublicApi::TUESDAY, 'slot_step_minutes' => 30]);
    });

    it('lets only the owner change periods', function () {
        createPeriod($this, ['date_from' => '2026-12-24', 'horizon_days' => 7], $this->masterToken)->assertForbidden();
        $id = createPeriod($this, ['date_from' => '2026-12-24', 'horizon_days' => 7])->json('data.id');

        rulesApi($this, 'PATCH', "booking-rules/periods/{$id}", ['horizon_days' => 5], ['If-Match' => '1'], $this->masterToken)->assertForbidden();
        rulesApi($this, 'DELETE', "booking-rules/periods/{$id}", token: $this->masterToken)->assertForbidden();
    });

    it('does not reach the rules of another tenant', function () {
        $other = MasterApi::member('owner', ['slug' => 'other-tenant']);
        Seed::bookingRules($other['tenant']);
        $otherToken = MasterApi::token($other['user'], $other['tenant']);
        $foreign = createPeriod($this, ['date_from' => '2026-12-24', 'horizon_days' => 7], $otherToken)->assertCreated()->json('data.id');

        rulesApi($this, 'GET', 'booking-rules/periods')->assertOk()->assertJsonCount(0, 'data');
        rulesApi($this, 'PATCH', "booking-rules/periods/{$foreign}", ['horizon_days' => 5], ['If-Match' => '1'])->assertNotFound();
        rulesApi($this, 'DELETE', "booking-rules/periods/{$foreign}")->assertNotFound();
        rulesApi($this, 'PUT', 'booking-rules', defaultRulesBody(['horizon_days' => 10]))->assertOk();

        expect((int) Seed::db()->table('booking_rules')->where('tenant_id', $other['tenant'])->whereNull('date_from')->value('horizon_days'))->toBe(60)
            ->and(Seed::db()->table('booking_rules')->where('id', $foreign)->value('horizon_days'))->toBe(7);
    });
});

describe('rules of the date in the booking windows', function () {
    it('applies the minimum lead time, buffers and step of the period only on its dates', function () {
        createPeriod($this, ['date_from' => PublicApi::MONDAY, 'date_to' => PublicApi::MONDAY, 'min_lead_minutes' => 300])->assertCreated();
        createPeriod($this, ['date_from' => PublicApi::TUESDAY, 'date_to' => PublicApi::TUESDAY, 'default_buffer_after_min' => 30])->assertCreated();

        // Пн: зараз 08:00 + 5 год → не раніше 13:00. Вт: перерва 30 хв після запису → крок 90 хв. Ср — загальні правила.
        expect(rulesSlotTimes($this, PublicApi::MONDAY))->toBe(['13:00', '14:00', '15:00', '16:00', '17:00'])
            ->and(rulesSlotTimes($this, PublicApi::TUESDAY))->toBe(['09:00', '10:30', '12:00', '13:30', '15:00', '16:30'])
            ->and(rulesSlotTimes($this, '2026-12-09'))->toHaveCount(9);
    });

    it('hides the dates of a period beyond its own horizon and keeps later dates within the default one', function () {
        createPeriod($this, ['date_from' => '2026-12-20', 'date_to' => '2026-12-31', 'horizon_days' => 3])->assertCreated();

        $days = $this->getJson("/api/public/v1/{$this->fixture['slug']}/availability/days?".http_build_query([
            'service' => $this->fixture['service'], 'staff' => $this->fixture['staff'], 'from' => '2026-12-14', 'to' => '2027-01-08',
        ]))->assertOk()->json('data.days');

        expect($days)->toContain('2026-12-18')
            ->not->toContain('2026-12-21')
            ->not->toContain('2026-12-31')
            ->toContain('2027-01-04')
            ->toContain('2027-01-08');
    });

    it('confirms bookings by the confirmation mode of their date', function () {
        createPeriod($this, ['date_from' => PublicApi::TUESDAY, 'date_to' => PublicApi::TUESDAY, 'confirmation_mode' => 'manual'])->assertCreated();

        bookAtRules($this, PublicApi::TUESDAY.' 10:00', '0671111111')->assertCreated()->assertJsonPath('data.status', 'pending');
        bookAtRules($this, '2026-12-09 10:00', '0672222222')->assertCreated()->assertJsonPath('data.status', 'confirmed');
    });
});

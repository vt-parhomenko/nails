<?php

use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Events\AppointmentChanged;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Записи в API майстра (задача 1.2.5; арх. 4.6, 6.1, 6.5, 7.4): запис майстром (STAFF, outside_hours), картка запису,
 * дії зі статусом за матрицею переходів, PATCH з If-Match, перенесення (не конфліктує саме з собою), журнали.
 *
 * Студія: власниця Олена й майстриня Марія, обидві пн–пт 09:00–18:00 з перервою 13:00–14:00; послуга 60 хв, 500 ₴.
 * «Зараз» — понеділок 07.12.2026 08:00 за Києвом; «завтра» — вівторок 08.12.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    Seed::bookingRules($this->tenant);
    $week = [];
    foreach ([1, 2, 3, 4, 5] as $day) {
        $week[] = [$day, '09:00', '18:00', 'work'];
        $week[] = [$day, '13:00', '14:00', 'break'];
    }
    foreach ([$this->owner['staff'], $this->master['staff']] as $staff) {
        Seed::weeklyTemplate($this->tenant, $staff, '2026-12-01', null, $week);
    }
    $this->service = Seed::service($this->tenant, 60, ['name' => 'Манікюр з покриттям', 'price_amount' => 50000]);
    $this->client = Seed::client($this->tenant, '+380671112233');
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function apptRequest(object $test, string $method, string $uri, array $body = [], ?string $token = null, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    // Заголовки тесту накопичуються між запитами: If-Match чи Idempotency-Key попереднього запиту тут не потрібні.
    $test->flushHeaders();

    return $test->withToken($token ?? $test->ownerToken)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function apptCreate(object $test, array $overrides = [], ?string $token = null, ?string $key = null): TestResponse
{
    return apptRequest($test, 'POST', 'appointments', array_merge([
        'client_id' => $test->client,
        'service_id' => $test->service,
        'start' => '2026-12-08T10:00:00+02:00',
    ], $overrides), $token, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

/**
 * Запис у БД напряму (Seed) з позицією; локальний час — Київ.
 *
 * @param  array<string, mixed>  $attributes
 */
function apptSeed(object $test, string $localStart, string $status = 'confirmed', ?string $staff = null, int $minutes = 60, array $attributes = []): string
{
    $start = CarbonImmutable::parse($localStart, 'Europe/Kyiv');
    $row = Seed::appointment($test->tenant, $staff ?? $test->owner['staff'], $test->client, $start->toIso8601String(), $start->addMinutes($minutes)->toIso8601String(),
        array_merge(['status' => $status, 'total_duration_min' => $minutes, 'total_price_amount' => 50000], $attributes));
    Seed::db()->table('appointments')->insert($row);
    Seed::appointmentItem($test->tenant, $row['id'], $test->service, ['name_snapshot' => 'Манікюр з покриттям', 'duration_min' => $minutes]);

    return $row['id'];
}

/**
 * @return list<object>
 */
function apptLogs(string $appointmentId): array
{
    return Seed::db()->table('action_log')->where('entity_id', $appointmentId)->orderBy('id')->get()->all();
}

/**
 * @return list<object>
 */
function apptEvents(string $appointmentId): array
{
    return Seed::db()->table('appointment_events')->where('appointment_id', $appointmentId)->orderBy('id')->get()->all();
}

function apptCalendarVersion(string $tenant): int
{
    return (int) Seed::db()->table('tenants')->where('id', $tenant)->value('calendar_version');
}

describe('POST /appointments', function () {
    it('books any time inside the working hours, confirmed at once, with journals', function () {
        $response = apptCreate($this, ['start' => '2026-12-08T10:15:00+02:00', 'notify_client' => true, 'staff_note' => '  Френч  '])
            ->assertCreated()
            ->assertJsonPath('data.staff_id', $this->owner['staff'])
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.source', 'staff_app')
            ->assertJsonPath('data.starts_at', '2026-12-08T10:15:00+02:00')
            ->assertJsonPath('data.ends_at', '2026-12-08T11:15:00+02:00')
            ->assertJsonPath('data.client', ['id' => $this->client, 'display_name' => 'Ірина', 'phone' => '+380671112233'])
            ->assertJsonPath('data.client_name_snapshot', 'Ірина')
            ->assertJsonPath('data.items.0.price_amount', 50000)
            ->assertJsonPath('data.staff_note', 'Френч')
            ->assertJsonPath('data.outside_hours', false)
            ->assertJsonPath('data.cancel_reason', null)
            ->assertJsonPath('data.version', 1);

        $id = $response->json('data.id');
        $row = Seed::db()->table('appointments')->where('id', $id)->sole();

        expect($row)->toMatchObject(['created_by_type' => 'staff', 'created_by_user_id' => $this->owner['user'], 'client_phone_snapshot' => '+380671112233'])
            ->and($row->confirmed_at)->not->toBeNull()
            ->and(apptEvents($id))->toHaveCount(1)
            ->and(apptEvents($id)[0])->toMatchObject(['event' => 'created', 'actor_type' => 'staff', 'actor_id' => $this->owner['staff']])
            ->and(json_decode(apptEvents($id)[0]->data, true))->toEqual(['status' => 'confirmed', 'source' => 'staff_app', 'notify_client' => true, 'outside_hours' => false])
            ->and(apptLogs($id)[0])->toMatchObject(['operation' => 'appointment.create', 'actor_type' => 'staff', 'user_id' => $this->owner['user'], 'version_after' => 1])
            ->and(json_decode(apptLogs($id)[0]->after, true))->toMatchArray(['status' => 'confirmed', 'staff_id' => $this->owner['staff'], 'outside_hours' => false])
            ->and(apptCalendarVersion($this->tenant))->toBe(1);
    });

    it('asks for an explicit confirmation outside the working hours and keeps the flag', function (string $localStart) {
        $start = CarbonImmutable::parse($localStart, 'Europe/Kyiv')->toIso8601String();

        apptCreate($this, ['start' => $start])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'outside_hours_confirmation_required')
            ->assertJsonPath('detail', 'Цей час поза графіком майстра. Підтвердіть запис поза графіком.');

        expect(Seed::db()->table('appointments')->count())->toBe(0);

        apptCreate($this, ['start' => $start, 'outside_hours' => true])
            ->assertCreated()
            ->assertJsonPath('data.outside_hours', true)
            ->assertJsonPath('data.status', 'confirmed');
    })->with([
        'на перерві' => ['2026-12-08 13:00'],
        'заходить на перерву' => ['2026-12-08 12:30'],
        'після кінця дня' => ['2026-12-08 17:30'],
        'вихідний' => ['2026-12-12 10:00'],
    ]);

    it('rejects an overlap with another appointment with the nearest windows of the whole grid', function () {
        apptSeed($this, '2026-12-08 10:00');

        apptCreate($this, ['start' => '2026-12-08T10:30:00+02:00', 'outside_hours' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'slot_taken')
            ->assertJsonPath('alternatives', [
                ['start' => '2026-12-08T09:00:00+02:00', 'end' => '2026-12-08T10:00:00+02:00', 'staff_id' => $this->owner['staff']],
                ['start' => '2026-12-08T11:00:00+02:00', 'end' => '2026-12-08T12:00:00+02:00', 'staff_id' => $this->owner['staff']],
                ['start' => '2026-12-08T12:00:00+02:00', 'end' => '2026-12-08T13:00:00+02:00', 'staff_id' => $this->owner['staff']],
            ]);

        expect(Seed::db()->table('appointments')->count())->toBe(1)
            ->and(Seed::db()->table('idempotency_keys')->count())->toBe(0);
    });

    it('replays the stored response for the same Idempotency-Key', function () {
        $key = (string) Str::uuid();
        $first = apptCreate($this, key: $key)->assertCreated();

        apptCreate($this, key: $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));
        apptCreate($this, ['start' => '2026-12-08T11:00:00+02:00'], key: $key)->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reuse');

        expect(Seed::db()->table('appointments')->count())->toBe(1);
    });

    it('creates a new client or links the one with the same phone', function () {
        $linked = apptCreate($this, ['client_id' => null, 'client' => ['name' => '  Іра   Коваль ', 'phone' => '067 111 22 33']])
            ->assertCreated()
            ->assertJsonPath('data.client.id', $this->client)
            ->assertJsonPath('data.client.display_name', 'Ірина')
            ->assertJsonPath('data.client_name_snapshot', 'Іра Коваль');

        $created = apptCreate($this, ['client_id' => null, 'client' => ['name' => 'Лена'], 'start' => '2026-12-08T11:00:00+02:00'])
            ->assertCreated()
            ->assertJsonPath('data.client.display_name', 'Лена')
            ->assertJsonPath('data.client.phone', null);

        expect($linked->json('data.client.id'))->toBe($this->client)
            ->and(Seed::db()->table('clients')->where('id', $created->json('data.client.id'))->sole())->toMatchObject([
                'phone_e164' => null, 'first_channel' => 'staff_app', 'created_by_staff_id' => $this->owner['staff'],
            ]);
    });

    it('validates the client, the selection and the time', function () {
        $other = MasterApi::member('owner');
        $foreignService = Seed::service($other['tenant']);
        $erased = Seed::client($this->tenant);
        Seed::db()->table('clients')->where('id', $erased)->update(['erased_at' => now()]);

        apptCreate($this, ['client_id' => null])->assertUnprocessable()->assertJsonPath('errors.client_id.0', 'Оберіть клієнта або вкажіть ім\'я нового.');
        apptCreate($this, ['client' => ['name' => 'Лена']])->assertUnprocessable()->assertJsonValidationErrors(['client_id']);
        apptCreate($this, ['client_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('errors.client_id.0', 'Цього клієнта немає. Оберіть іншого чи створіть нового.');
        apptCreate($this, ['client_id' => $erased])->assertUnprocessable()->assertJsonValidationErrors(['client_id']);
        apptCreate($this, ['client_id' => null, 'client' => ['name' => 'Лена', 'phone' => '044 123 45 67']])->assertUnprocessable()->assertJsonValidationErrors(['client.phone']);
        apptCreate($this, ['client_id' => null, 'client' => ['name' => "Лена\u{0007}"]])->assertUnprocessable()->assertJsonValidationErrors(['client.name']);
        apptCreate($this, ['service_id' => $foreignService])->assertUnprocessable()->assertJsonValidationErrors(['service_id']);
        apptCreate($this, ['staff_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors(['staff_id']);
        apptCreate($this, ['start' => '2026-12-08 10:00'])->assertUnprocessable()->assertJsonValidationErrors(['start']);
        apptCreate($this, ['start' => '2028-12-08T10:00:00+02:00'])->assertUnprocessable()->assertJsonValidationErrors(['start']);
        apptCreate($this, ['start' => '2026-10-01T10:00:00+03:00'])->assertUnprocessable()->assertJsonValidationErrors(['start']);

        expect(Seed::db()->table('appointments')->count())->toBe(0);
    });

    it('books a studio master only to herself and lets the owner book anyone', function () {
        apptCreate($this, [], $this->masterToken)->assertCreated()->assertJsonPath('data.staff_id', $this->master['staff']);
        apptCreate($this, ['staff_id' => $this->owner['staff']], $this->masterToken)->assertForbidden()->assertJsonPath('code', 'forbidden');
        apptCreate($this, ['staff_id' => $this->master['staff'], 'start' => '2026-12-08T11:00:00+02:00'])->assertCreated()->assertJsonPath('data.staff_id', $this->master['staff']);
    });

    it('records a past visit within a month', function () {
        apptCreate($this, ['start' => '2026-12-04T10:00:00+02:00'])->assertCreated()->assertJsonPath('data.status', 'confirmed');
    });
});

describe('GET /appointments/{id}', function () {
    it('shows the own appointment and hides foreign ones', function () {
        $own = apptSeed($this, '2026-12-08 10:00', attributes: ['cancel_reason' => null]);
        $masters = apptSeed($this, '2026-12-08 10:00', staff: $this->master['staff']);
        $other = MasterApi::member('owner');

        apptRequest($this, 'GET', "appointments/{$own}")->assertOk()->assertJsonPath('data.id', $own)->assertJsonPath('data.items.0.name', 'Манікюр з покриттям');
        apptRequest($this, 'GET', "appointments/{$masters}")->assertOk();
        apptRequest($this, 'GET', "appointments/{$masters}", token: $this->masterToken)->assertOk();
        apptRequest($this, 'GET', "appointments/{$own}", token: $this->masterToken)->assertNotFound()->assertJsonPath('code', 'not_found');
        apptRequest($this, 'GET', "appointments/{$own}", token: MasterApi::token($other['user'], $other['tenant']))->assertNotFound();
        apptRequest($this, 'GET', 'appointments/'.strtoupper($own))->assertNotFound();
        apptRequest($this, 'POST', "appointments/{$own}/cancel", token: $this->masterToken)->assertNotFound();
    });
});

describe('status actions', function () {
    it('allows only the transitions of arch. 4.6 and journals each of them', function (string $status, string $action, ?string $to) {
        Event::fake([AppointmentChanged::class]);
        $id = apptSeed($this, '2026-12-04 10:00', $status);
        $body = $action === 'reschedule' ? ['start' => '2026-12-08T10:00:00+02:00'] : [];
        $response = apptRequest($this, 'POST', "appointments/{$id}/{$action}", $body);

        if ($to === null) {
            $response->assertUnprocessable()
                ->assertJsonPath('code', 'invalid_status_transition')
                ->assertJsonPath('appointment_status', $status);

            expect(Seed::db()->table('appointments')->where('id', $id)->value('version'))->toBe(1)
                ->and(apptLogs($id))->toBe([])
                ->and(apptEvents($id))->toBe([]);

            return;
        }

        $response->assertOk()->assertJsonPath('data.status', $to)->assertJsonPath('data.version', 2);
        $operation = 'appointment.'.str_replace('-', '_', $action);
        $log = apptLogs($id)[0];

        expect($log)->toMatchObject(['operation' => $operation, 'actor_type' => 'staff', 'actor_id' => $this->owner['staff'], 'user_id' => $this->owner['user'], 'version_after' => 2])
            ->and(json_decode((string) $log->before, true))->toMatchArray($action === 'reschedule' ? ['starts_at' => '2026-12-04T08:00:00+00:00'] : ['status' => $status])
            ->and(json_decode((string) $log->after, true))->toMatchArray($action === 'reschedule' ? ['starts_at' => '2026-12-08T08:00:00+00:00'] : ['status' => $to])
            ->and(apptEvents($id))->toHaveCount(1)
            ->and(apptCalendarVersion($this->tenant))->toBe(1);

        Event::assertDispatched(AppointmentChanged::class, fn (AppointmentChanged $e): bool => $e->appointmentId === $id && $e->actor === ActorKind::Staff);
    })->with(function (): array {
        $allowed = [
            'pending' => ['confirm' => 'confirmed', 'decline' => 'declined', 'cancel' => 'cancelled', 'reschedule' => 'pending'],
            'confirmed' => ['cancel' => 'cancelled', 'complete' => 'completed', 'no-show' => 'no_show', 'reschedule' => 'confirmed'],
        ];
        $cases = [];

        foreach (['pending', 'confirmed', 'completed', 'cancelled', 'declined', 'no_show'] as $status) {
            foreach (['confirm', 'decline', 'cancel', 'complete', 'no-show', 'reschedule'] as $action) {
                $cases["{$status} → {$action}"] = [$status, $action, $allowed[$status][$action] ?? null];
            }
        }

        return $cases;
    });

    it('cancels with a reason and frees the time', function () {
        Event::fake([AppointmentChanged::class]);
        $id = apptSeed($this, '2026-12-08 10:00');

        apptRequest($this, 'POST', "appointments/{$id}/cancel", ['reason' => 'undo'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        apptRequest($this, 'POST', "appointments/{$id}/cancel", ['reason' => 'master_unavailable', 'notify_client' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancelled_by', 'staff')
            ->assertJsonPath('data.cancel_reason', 'master_unavailable')
            ->assertJsonPath('data.cancelled_at', fn (mixed $at): bool => is_string($at) && str_ends_with($at, '+02:00'));

        expect(json_decode((string) apptLogs($id)[0]->after, true))->toEqual(['status' => 'cancelled', 'cancelled_by' => 'staff', 'cancel_reason' => 'master_unavailable', 'notify_client' => true])
            ->and(json_decode((string) apptEvents($id)[0]->data, true))->toEqual(['from' => 'confirmed', 'to' => 'cancelled', 'reason' => 'master_unavailable', 'notify_client' => true]);

        Event::assertDispatched(AppointmentChanged::class, fn (AppointmentChanged $e): bool => $e->type === AppointmentEventType::Cancelled
            && $e->staffIds === [$this->owner['staff']] && $e->dates === ['2026-12-08']);

        // Час вільний: майстер ставить туди новий запис.
        apptCreate($this, ['start' => '2026-12-08T10:00:00+02:00'])->assertCreated();
    });

    it('completes only a started appointment, with the final amount defaulting to the total', function () {
        $tomorrow = apptSeed($this, '2026-12-08 10:00');
        $past = apptSeed($this, '2026-12-04 10:00', attributes: ['total_price_amount' => 65000]);
        $paid = apptSeed($this, '2026-12-04 12:00');

        apptRequest($this, 'POST', "appointments/{$tomorrow}/complete")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_status_transition')
            ->assertJsonPath('detail', 'Запис ще не почався.')
            ->assertJsonPath('appointment_status', 'confirmed');
        apptRequest($this, 'POST', "appointments/{$tomorrow}/no-show")->assertUnprocessable()->assertJsonPath('detail', 'Запис ще не почався.');

        apptRequest($this, 'POST', "appointments/{$past}/complete")->assertOk()->assertJsonPath('data.final_price_amount', 65000);
        apptRequest($this, 'POST', "appointments/{$paid}/complete", ['final_price_amount' => 45000])->assertOk()->assertJsonPath('data.final_price_amount', 45000);
        apptRequest($this, 'POST', "appointments/{$paid}/complete", ['final_price_amount' => -1])->assertUnprocessable()->assertJsonValidationErrors(['final_price_amount']);

        expect(json_decode((string) apptLogs($paid)[0]->after, true))->toEqual(['status' => 'completed', 'final_price_amount' => 45000])
            ->and(json_decode((string) apptLogs($paid)[0]->before, true))->toEqual(['status' => 'confirmed', 'final_price_amount' => null]);
    });

    it('checks If-Match when it is sent', function () {
        $id = apptSeed($this, '2026-12-08 10:00', 'pending');

        apptRequest($this, 'POST', "appointments/{$id}/confirm", headers: ['If-Match' => 'abc'])->assertStatus(428)->assertJsonPath('code', 'precondition_required');
        apptRequest($this, 'POST', "appointments/{$id}/confirm", headers: ['If-Match' => '2'])->assertStatus(412)->assertJsonPath('code', 'version_mismatch');
        apptRequest($this, 'POST', "appointments/{$id}/confirm", headers: ['If-Match' => '"1"'])->assertOk()->assertJsonPath('data.version', 2);
        apptRequest($this, 'POST', "appointments/{$id}/cancel", headers: ['If-Match' => '1'])->assertStatus(412);
        apptRequest($this, 'POST', "appointments/{$id}/cancel")->assertOk()->assertJsonPath('data.version', 3);
    });
});

describe('PATCH /appointments/{id}', function () {
    it('changes the note and the final amount with If-Match, without logging the note text', function () {
        $id = apptSeed($this, '2026-12-04 10:00', attributes: ['staff_note' => 'Старе']);

        apptRequest($this, 'PATCH', "appointments/{$id}", ['staff_note' => 'Нове'])->assertStatus(428);
        apptRequest($this, 'PATCH', "appointments/{$id}", ['staff_note' => 'Нове'], headers: ['If-Match' => '7'])->assertStatus(412);
        apptRequest($this, 'PATCH', "appointments/{$id}", ['final_price_amount' => 40000], headers: ['If-Match' => '1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.final_price_amount.0', 'Фактичну суму можна вказати лише для виконаного запису.');
        apptRequest($this, 'PATCH', "appointments/{$id}", ['staff_note' => 'Алергія на ацетон'], headers: ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.staff_note', 'Алергія на ацетон')
            ->assertJsonPath('data.version', 2);
        apptRequest($this, 'PATCH', "appointments/{$id}", ['staff_note' => 'Алергія на ацетон'], headers: ['If-Match' => '2'])->assertOk()->assertJsonPath('data.version', 2);

        apptRequest($this, 'POST', "appointments/{$id}/complete")->assertOk();
        apptRequest($this, 'PATCH', "appointments/{$id}", ['final_price_amount' => 40000, 'staff_note' => ''], headers: ['If-Match' => '3'])
            ->assertOk()
            ->assertJsonPath('data.final_price_amount', 40000)
            ->assertJsonPath('data.staff_note', null);

        $logs = apptLogs($id);

        expect($logs)->toHaveCount(3)
            ->and(json_decode((string) $logs[0]->after, true))->toBe(['staff_note' => true])
            ->and(json_decode((string) $logs[2]->before, true))->toEqual(['staff_note' => true, 'final_price_amount' => 50000])
            ->and(json_decode((string) $logs[2]->after, true))->toEqual(['staff_note' => false, 'final_price_amount' => 40000])
            ->and(implode(' ', array_map(fn (object $log): string => (string) $log->after.(string) $log->before, $logs)))->not->toContain('ацетон')
            ->and(apptCalendarVersion($this->tenant))->toBe(1);
    });
});

describe('POST /appointments/{id}/reschedule', function () {
    it('moves the same appointment and does not conflict with its own old time', function () {
        $id = apptSeed($this, '2026-12-08 10:00');

        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T10:30:00+02:00', 'notify_client' => true])
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.starts_at', '2026-12-08T10:30:00+02:00')
            ->assertJsonPath('data.ends_at', '2026-12-08T11:30:00+02:00')
            ->assertJsonPath('data.items.0.duration_min', 60)
            ->assertJsonPath('data.version', 2);

        expect(Seed::db()->table('appointments')->count())->toBe(1)
            ->and(json_decode((string) apptLogs($id)[0]->before, true))->toEqual(['starts_at' => '2026-12-08T08:00:00+00:00', 'ends_at' => '2026-12-08T09:00:00+00:00'])
            ->and(json_decode((string) apptLogs($id)[0]->after, true))->toEqual(['starts_at' => '2026-12-08T08:30:00+00:00', 'ends_at' => '2026-12-08T09:30:00+00:00', 'notify_client' => true])
            ->and(json_decode((string) apptEvents($id)[0]->data, true))->toMatchArray(['from' => '2026-12-08T08:00:00+00:00', 'to' => '2026-12-08T08:30:00+00:00', 'notify_client' => true])
            ->and(apptCalendarVersion($this->tenant))->toBe(1);

        // Той самий час — нічого не пишеться.
        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T10:30:00+02:00'])->assertOk()->assertJsonPath('data.version', 2);
        expect(apptLogs($id))->toHaveCount(1);
    });

    it('rejects an overlap with another appointment and offers windows without the own one', function () {
        $id = apptSeed($this, '2026-12-08 10:00');
        apptSeed($this, '2026-12-08 12:00');

        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T12:30:00+02:00', 'outside_hours' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'slot_taken')
            ->assertJsonPath('alternatives.*.start', ['2026-12-08T10:00:00+02:00', '2026-12-08T11:00:00+02:00', '2026-12-08T14:00:00+02:00']);

        expect(Seed::db()->table('appointments')->where('id', $id)->value('version'))->toBe(1);
    });

    it('asks for a confirmation outside the working hours', function () {
        $id = apptSeed($this, '2026-12-08 10:00');

        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T13:00:00+02:00'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'outside_hours_confirmation_required');
        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T13:00:00+02:00', 'outside_hours' => true])
            ->assertOk()
            ->assertJsonPath('data.outside_hours', true);
        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T15:00:00+02:00'])
            ->assertOk()
            ->assertJsonPath('data.outside_hours', false);
    });

    it('moves to another master and service with their duration and price', function () {
        $id = apptSeed($this, '2026-12-08 10:00');
        $short = Seed::service($this->tenant, 30, ['name' => 'Зняття', 'price_amount' => 20000]);
        Seed::staffService($this->tenant, $this->master['staff'], $this->service, 90, 60000);

        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T11:00:00+02:00', 'staff_id' => $this->master['staff']])
            ->assertOk()
            ->assertJsonPath('data.staff_id', $this->master['staff'])
            ->assertJsonPath('data.ends_at', '2026-12-08T12:30:00+02:00')
            ->assertJsonPath('data.total_price_amount', 60000)
            ->assertJsonPath('data.items', [['service_id' => $this->service, 'name' => 'Манікюр з покриттям', 'kind' => 'main', 'duration_min' => 90, 'price_amount' => 60000]]);

        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T11:00:00+02:00', 'service_id' => $short])
            ->assertOk()
            ->assertJsonPath('data.ends_at', '2026-12-08T11:30:00+02:00')
            ->assertJsonPath('data.items.0.name', 'Зняття');

        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T11:00:00+02:00', 'addon_ids' => [$short]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['addon_ids']);

        expect(json_decode((string) apptLogs($id)[0]->after, true))->toMatchArray(['staff_id' => $this->master['staff'], 'total_duration_min' => 90, 'service_id' => $this->service]);
    });

    it('lets a studio master move only her own appointments to herself', function () {
        $id = apptSeed($this, '2026-12-08 10:00', staff: $this->master['staff']);

        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T11:00:00+02:00', 'staff_id' => $this->owner['staff']], $this->masterToken)
            ->assertForbidden();
        apptRequest($this, 'POST', "appointments/{$id}/reschedule", ['start' => '2026-12-08T11:00:00+02:00'], $this->masterToken)->assertOk();
    });
});

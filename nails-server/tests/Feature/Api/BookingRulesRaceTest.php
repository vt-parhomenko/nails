<?php

use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Concurrency\ParallelRequests;
use Tests\Support\Schema\Seed;

/*
 * Зміна правил запису проти паралельного запису (задача 1.2.3, «Готово, коли»; арх. 6.5): зміна бере ексклюзивний
 * key(tenant, 'rules'), запис — спільний, тож вони серіалізуються, і запис отримує або старі правила цілком, або нові.
 * Запити — окремі процеси PHP у реальному часі: дата — найближчий вівторок щонайменше за два дні від сьогодні.
 * Ознака правил, за якими пройшов запис, — його статус: auto → confirmed, manual → pending.
 */

beforeEach(function () {
    $this->a = PublicApi::tenant();
    $this->owner = MasterApi::member('owner', tenantId: $this->a['tenant'], name: 'Власниця');
    $this->token = MasterApi::token($this->owner['user'], $this->a['tenant']);
    $this->day = CarbonImmutable::now(PublicApi::TZ)->addDays(2)->next(CarbonImmutable::TUESDAY)->toDateString();
    $this->rulesKey = ParallelRequests::advisoryKey("{$this->a['tenant']}::rules");
});

/**
 * PUT /booking-rules: загальні правила фікстури з ручним підтвердженням.
 *
 * @return array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>}
 */
function manualConfirmationRequest(object $test): array
{
    return [
        'method' => 'PUT',
        'uri' => '/api/v1/booking-rules',
        'headers' => ['Authorization' => "Bearer {$test->token}"],
        'body' => [
            'min_lead_minutes' => 0, 'horizon_days' => 60, 'slot_step_minutes' => null, 'default_buffer_before_min' => 0,
            'default_buffer_after_min' => 0, 'compaction_enabled' => false, 'compaction_slots' => 3, 'confirmation_mode' => 'manual',
            'allow_any_staff' => false, 'reminders_enabled' => true, 'reminder_time' => '18:00',
        ],
    ];
}

/**
 * @return array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>}
 */
function rulesRaceBooking(object $test, string $time, string $phone): array
{
    return [
        'method' => 'POST',
        'uri' => "/api/public/v1/{$test->a['slug']}/bookings",
        'headers' => [EnsureIdempotency::HEADER => PublicApi::key()],
        'body' => PublicApi::booking($test->a, "{$test->day} {$time}", ['phone' => $phone]),
    ];
}

it('makes a rules change wait for a booking that already holds the shared rules lock', function () {
    // Бар'єр — ключ майстер-день: запис уже взяв спільні rules і schedule і стоїть на ньому.
    $dayKey = "{$this->a['tenant']}:{$this->a['staff']}:{$this->day}";
    DB::connection('pgsql_migrator')->select('select pg_advisory_lock(hashtextextended(?, 0))', [$dayKey]);
    $change = null;

    [$booking] = ParallelRequests::run([rulesRaceBooking($this, '10:00', '0671111111')], function () use ($dayKey, &$change) {
        ParallelRequests::waitUntil(fn () => in_array(ParallelRequests::advisoryKey($dayKey), ParallelRequests::advisoryKeys(granted: false), true)
            && in_array($this->rulesKey, ParallelRequests::advisoryKeys(granted: true, mode: 'ShareLock'), true), 'the booking holds the rules lock and waits for the day');

        [$change] = ParallelRequests::run([manualConfirmationRequest($this)], function () use ($dayKey) {
            ParallelRequests::waitUntil(fn () => in_array($this->rulesKey, ParallelRequests::advisoryKeys(granted: false), true), 'the rules change waits for the rules lock');
            DB::connection('pgsql_migrator')->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$dayKey]);
        });
    });

    // Запис пройшов за старими правилами (auto) і закомічений раніше, зміна — після нього.
    expect($booking['status'])->toBe(201)
        ->and($booking['body']['data']['status'])->toBe('confirmed')
        ->and($change['status'])->toBe(200)
        ->and($change['body']['data']['confirmation_mode'])->toBe('manual');

    // Наступний запис — уже за новими.
    [$next] = ParallelRequests::run([rulesRaceBooking($this, '12:00', '0672222222')]);
    expect($next['status'])->toBe(201)->and($next['body']['data']['status'])->toBe('pending');
});

it('makes a booking wait for a rules change in progress and then apply the new rules', function () {
    // Зміна правил узяла ексклюзивний lock і стоїть на рядку тенанта (calendar_version++), який тримає тест.
    // FOR NO KEY UPDATE: перевірки FK (FOR KEY SHARE) на tenants мають проходити.
    $db = DB::connection('pgsql_migrator');
    $db->beginTransaction();
    $db->select('select id from tenants where id = ? for no key update', [$this->a['tenant']]);
    $booking = null;

    [$change] = ParallelRequests::run([manualConfirmationRequest($this)], function () use ($db, &$booking) {
        ParallelRequests::waitUntil(fn () => in_array($this->rulesKey, ParallelRequests::advisoryKeys(granted: true, mode: 'ExclusiveLock'), true), 'the rules change holds the rules lock');

        [$booking] = ParallelRequests::run([rulesRaceBooking($this, '10:00', '0671111111')], function () use ($db) {
            ParallelRequests::waitUntil(fn () => in_array($this->rulesKey, ParallelRequests::advisoryKeys(granted: false), true), 'the booking waits for the rules lock');
            $db->commit();
        });
    });

    expect($change['status'])->toBe(200)
        // Запис дочекався коміту зміни й перевірявся вже за новими правилами: manual → pending.
        ->and($booking['status'])->toBe(201)
        ->and($booking['body']['data']['status'])->toBe('pending')
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->value('status'))->toBe('pending');
});

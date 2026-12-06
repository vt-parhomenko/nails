<?php

use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Concurrency\ParallelRequests;
use Tests\Support\Schema\Seed;

/*
 * Виняток розкладу проти паралельного запису на ту саму дату (задача 1.2.2, «Готово, коли»; арх. 6.5): мутація
 * розкладу бере ексклюзивний key(tenant, staff, 'schedule'), запис — спільний, тож вони серіалізуються. Запити —
 * окремі процеси PHP (ParallelRequests), що живуть у реальному часі: дата — найближчий вівторок щонайменше за два
 * дні від сьогодні.
 */

beforeEach(function () {
    $this->a = PublicApi::tenant();
    $this->owner = MasterApi::member('owner', tenantId: $this->a['tenant'], name: 'Власниця');
    $this->token = MasterApi::token($this->owner['user'], $this->a['tenant']);
    $this->day = CarbonImmutable::now(PublicApi::TZ)->addDays(2)->next(CarbonImmutable::TUESDAY)->toDateString();
});

/**
 * @return array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>}
 */
function dayOffRequest(object $test): array
{
    return [
        'method' => 'POST',
        'uri' => "/api/v1/staff/{$test->a['staff']}/schedule/exceptions",
        'headers' => ['Authorization' => "Bearer {$test->token}"],
        'body' => ['date_from' => $test->day, 'mode' => 'day_off'],
    ];
}

/**
 * @return array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>}
 */
function bookingRequest(object $test): array
{
    return [
        'method' => 'POST',
        'uri' => "/api/public/v1/{$test->a['slug']}/bookings",
        'headers' => [EnsureIdempotency::HEADER => PublicApi::key()],
        'body' => PublicApi::booking($test->a, $test->day.' 10:00'),
    ];
}

/**
 * Ключі advisory-lock (bigint з classid/objid pg_locks) сесій цієї БД: на які чекають ($granted = false) або які
 * тримають у режимі $mode.
 *
 * @return list<int>
 */
function advisoryKeys(bool $granted, ?string $mode = null): array
{
    return array_map(fn (object $row): int => (int) $row->lock_key, DB::connection('pgsql_migrator')->select(
        // Без pg_stat_activity: у відкритій транзакції тесту він показує знімок на її початок, а pg_locks — завжди поточний.
        "select (l.classid::bigint << 32) | l.objid::bigint as lock_key from pg_locks l
          where l.granted = ? and l.locktype = 'advisory' and l.database = (select oid from pg_database where datname = current_database())
            and (?::text is null or l.mode = ?::text)",
        [$granted, $mode, $mode],
    ));
}

function advisoryKey(string $text): int
{
    return (int) DB::connection('pgsql_migrator')->scalar('select hashtextextended(?, 0)', [$text]);
}

/**
 * Чекає, доки виконається умова над pg_locks (сесії інших процесів), щонайбільше 30 с.
 *
 * @param  Closure(): bool  $condition
 */
function waitForLocks(Closure $condition, string $what): void
{
    $deadline = microtime(true) + 30;

    while (! $condition()) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out waiting until {$what}.");
        }

        usleep(50_000);
    }
}

it('makes a new exception wait for the shared schedule lock of a booking in progress on the same date', function () {
    // Бар'єр — ключ майстер-день: запис уже взяв спільні rules і schedule і стоїть на ньому.
    $dayKey = "{$this->a['tenant']}:{$this->a['staff']}:{$this->day}";
    $scheduleKey = advisoryKey("{$this->a['tenant']}:{$this->a['staff']}:schedule");
    DB::connection('pgsql_migrator')->select('select pg_advisory_lock(hashtextextended(?, 0))', [$dayKey]);
    $exception = null;

    [$booking] = ParallelRequests::run([bookingRequest($this)], function () use ($dayKey, $scheduleKey, &$exception) {
        waitForLocks(fn () => in_array(advisoryKey($dayKey), advisoryKeys(granted: false), true)
            && in_array($scheduleKey, advisoryKeys(granted: true, mode: 'ShareLock'), true), 'the booking holds the schedule lock and waits for the day');

        [$exception] = ParallelRequests::run([dayOffRequest($this)], function () use ($dayKey, $scheduleKey) {
            // Виняток чекає саме на lock розкладу, а не проходить повз запис.
            waitForLocks(fn () => in_array($scheduleKey, advisoryKeys(granted: false), true), 'the exception waits for the schedule lock');
            DB::connection('pgsql_migrator')->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$dayKey]);
        });
    });

    expect($booking['status'])->toBe(201)
        ->and($exception['status'])->toBe(201)
        // Запис закомічено раніше: «вихідний» з'явився вже після нього, і майстер бачить запис у цей день.
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(1)
        ->and(Seed::db()->table('schedule_exceptions')->where('tenant_id', $this->a['tenant'])->count())->toBe(1)
        ->and((int) Seed::db()->table('tenants')->where('id', $this->a['tenant'])->value('calendar_version'))->toBe(2);
});

it('makes a booking wait for an exception in progress and then refuses the closed day', function () {
    // Виняток узяв ексклюзивний lock розкладу й стоїть на рядку тенанта (calendar_version++), який тримає тест.
    // FOR NO KEY UPDATE, а не FOR UPDATE: перевірки FK (FOR KEY SHARE) на tenants мають проходити, інакше запис
    // зупинився б на вставці ключа ідемпотентності, ще до lock розкладу.
    $scheduleKey = advisoryKey("{$this->a['tenant']}:{$this->a['staff']}:schedule");
    $db = DB::connection('pgsql_migrator');
    $db->beginTransaction();
    $db->select('select id from tenants where id = ? for no key update', [$this->a['tenant']]);
    $booking = null;

    [$exception] = ParallelRequests::run([dayOffRequest($this)], function () use ($db, $scheduleKey, &$booking) {
        waitForLocks(fn () => in_array($scheduleKey, advisoryKeys(granted: true, mode: 'ExclusiveLock'), true), 'the exception holds the schedule lock');

        [$booking] = ParallelRequests::run([bookingRequest($this)], function () use ($db, $scheduleKey) {
            waitForLocks(fn () => in_array($scheduleKey, advisoryKeys(granted: false), true), 'the booking waits for the schedule lock');
            $db->commit();
        });
    });

    expect($exception['status'])->toBe(201)
        // Тихого запису у вихідний немає: повторна перевірка під lock бачить закритий день.
        ->and($booking['status'])->toBe(409)
        ->and($booking['body']['code'])->toBe('slot_taken')
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(0);
});

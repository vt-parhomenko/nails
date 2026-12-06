<?php

use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Concurrency\ParallelRequests;
use Tests\Support\Schema\Seed;

/*
 * Гонки «будь-якого майстра» в студії (задача 1.2.4, «Готово, коли»; арх. 6.4, 6.5, 6.6 «Гонка в студії», «Гонка з
 * розкладом»): запис бере спільний lock розкладу й ексклюзивний майстер-день на всіх кандидатів за staff_id, до
 * перевірок, тож паралельні записи з різним порядком призначення не дають дедлоку чи 500, а «вихідний» майстра й
 * запис серіалізуються — тихого запису у вихідний немає.
 *
 * Запити — окремі процеси PHP (ParallelRequests) у реальному часі: дата — найближчий вівторок щонайменше за два дні.
 * Студія: Анна (position 1) і Богдана (position 2), пн–пт 09:00–18:00, послуга 60 хв, без ущільнення.
 */

beforeEach(function () {
    $this->a = PublicApi::tenant(['mode' => 'studio'], ['allow_any_staff' => true]);
    Seed::db()->table('staff')->where('id', $this->a['staff'])->update(['display_name' => 'Анна', 'position' => 1]);
    $this->anna = $this->a['staff'];
    $this->bohdana = Seed::staff($this->a['tenant'], null, ['display_name' => 'Богдана', 'position' => 2]);
    Seed::weeklyTemplate($this->a['tenant'], $this->bohdana, '2026-01-01', null, array_map(
        fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
        [1, 2, 3, 4, 5],
    ));
    $this->day = CarbonImmutable::now(PublicApi::TZ)->addDays(2)->next(CarbonImmutable::TUESDAY)->toDateString();
    // Порядок lock-ів — за staff_id (TenantLocks::forBooking).
    $this->lockOrder = [$this->anna, $this->bohdana];
    sort($this->lockOrder, SORT_STRING);
});

/**
 * @return array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>}
 */
function anyStaffRaceRequest(object $test, string $localStart, string $phone): array
{
    return [
        'method' => 'POST',
        'uri' => "/api/public/v1/{$test->a['slug']}/bookings",
        'headers' => [EnsureIdempotency::HEADER => PublicApi::key()],
        'body' => PublicApi::booking($test->a, $localStart, ['staff_id' => null, 'phone' => $phone]),
    ];
}

function anyStaffRaceBusy(object $test, string $staffId, string $localStart): void
{
    $start = CarbonImmutable::parse($localStart, PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment(
        $test->a['tenant'], $staffId, Seed::client($test->a['tenant']), $start->toIso8601String(), $start->addHour()->toIso8601String(),
    ));
}

function anyStaffDayKey(object $test, string $staffId, ?string $date = null): string
{
    return "{$test->a['tenant']}:{$staffId}:".($date ?? $test->day);
}

/**
 * Сесійний advisory-lock бар'єра на текст ключа TenantLocks.
 *
 * @return Closure(): void відпускає бар'єр
 */
function anyStaffBarrier(string $key): Closure
{
    DB::connection('pgsql_migrator')->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);

    return fn () => DB::connection('pgsql_migrator')->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
}

/** Скільки сесій зараз чекають саме на цей ключ. */
function anyStaffWaiting(string $key): int
{
    return count(array_keys(ParallelRequests::advisoryKeys(granted: false), ParallelRequests::advisoryKey($key), true));
}

/**
 * «Вихідний» Анни на дату гонки від її власного токена (API майстра).
 *
 * @return array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>}
 */
function annaDayOffRequest(object $test): array
{
    return [
        'method' => 'POST',
        'uri' => "/api/v1/staff/{$test->anna}/schedule/exceptions",
        'headers' => ['Authorization' => "Bearer {$test->token}"],
        'body' => ['date_from' => $test->day, 'mode' => 'day_off'],
    ];
}

it('gives two parallel any-staff bookings of the same time to two different masters', function () {
    $key = anyStaffDayKey($this, $this->lockOrder[0]);
    $release = anyStaffBarrier($key);
    $local = "{$this->day} 10:00";

    $results = ParallelRequests::run([
        anyStaffRaceRequest($this, $local, '0671110001'),
        anyStaffRaceRequest($this, $local, '0671110002'),
    ], function () use ($key, $release) {
        ParallelRequests::waitUntil(fn () => anyStaffWaiting($key) === 2, 'both bookings wait for the first staff-day lock');
        $release();
    });

    $staff = array_map(fn (array $r) => $r['body']['data']['staff']['id'] ?? null, $results);
    sort($staff);
    $expected = [$this->anna, $this->bohdana];
    sort($expected);

    expect(array_column($results, 'status'))->toBe([201, 201])
        ->and($staff)->toBe($expected)
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(2);
});

it('answers 201 and 409 when only one master is free at that time', function () {
    anyStaffRaceBusy($this, $this->bohdana, "{$this->day} 10:00");
    $key = anyStaffDayKey($this, $this->lockOrder[0]);
    $release = anyStaffBarrier($key);
    $local = "{$this->day} 10:00";

    $results = ParallelRequests::run([
        anyStaffRaceRequest($this, $local, '0671120001'),
        anyStaffRaceRequest($this, $local, '0671120002'),
    ], function () use ($key, $release) {
        ParallelRequests::waitUntil(fn () => anyStaffWaiting($key) === 2, 'both bookings wait for the first staff-day lock');
        $release();
    });

    $statuses = array_column($results, 'status');
    sort($statuses);
    $conflict = collect($results)->firstWhere('status', 409);
    $created = collect($results)->firstWhere('status', 201);

    expect($statuses)->toBe([201, 409])
        ->and($created['body']['data']['staff']['id'])->toBe($this->anna)
        ->and($conflict['body']['code'])->toBe('slot_taken')
        ->and($conflict['body']['alternatives'])->toHaveCount(3);
});

it('never deadlocks or fails with 500 when any-staff bookings with opposite candidate orders race', function () {
    // Різний порядок призначення: об 11:00 першою йде Анна (впритул до її 10:00), о 13:00 — Богдана (до її 14:00).
    // Lock-и ж обидва запити беруть в одному порядку — за staff_id.
    $rounds = [$this->day];
    for ($week = 1; $week <= 3; $week++) {
        $rounds[] = CarbonImmutable::parse($this->day)->addWeeks($week)->toDateString();
    }

    foreach ($rounds as $i => $date) {
        anyStaffRaceBusy($this, $this->anna, "{$date} 10:00");
        anyStaffRaceBusy($this, $this->bohdana, "{$date} 14:00");
        $requests = [
            anyStaffRaceRequest($this, "{$date} 11:00", '06713000'.$i.'1'),
            anyStaffRaceRequest($this, "{$date} 13:00", '06713000'.$i.'2'),
        ];

        if ($i === 0) {
            // Перший раунд — з бар'єром: перетин транзакцій гарантований.
            $key = anyStaffDayKey($this, $this->lockOrder[0], $date);
            $release = anyStaffBarrier($key);
            $results = ParallelRequests::run($requests, function () use ($key, $release) {
                ParallelRequests::waitUntil(fn () => anyStaffWaiting($key) === 2, 'both bookings wait for the first staff-day lock');
                $release();
            });
        } else {
            $results = ParallelRequests::run($requests);
        }

        expect(array_column($results, 'status'))->toBe([201, 201], "round {$date}")
            ->and($results[0]['body']['data']['staff']['id'])->toBe($this->anna)
            ->and($results[1]['body']['data']['staff']['id'])->toBe($this->bohdana);
    }

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(4 * count($rounds));
});

describe('day off against an any-staff booking', function () {
    beforeEach(function () {
        // Власниця — та сама Анна (її запис staff), тож «вихідний» ставить собі.
        $user = Seed::user();
        Seed::membership($this->a['tenant'], $user, $this->anna);
        $this->token = MasterApi::token($user, $this->a['tenant']);
    });

    it('gives the booking to the other master when the day off of the preferred one commits first', function () {
        // «Вихідний» Анни взяв ексклюзивний lock її розкладу й стоїть на рядку тенанта (calendar_version++), який
        // тримає тест (FOR NO KEY UPDATE: перевірки FK на tenants мають проходити).
        $scheduleKey = ParallelRequests::advisoryKey("{$this->a['tenant']}:{$this->anna}:schedule");
        $db = DB::connection('pgsql_migrator');
        $db->beginTransaction();
        $db->select('select id from tenants where id = ? for no key update', [$this->a['tenant']]);
        $booking = null;

        [$exception] = ParallelRequests::run([annaDayOffRequest($this)], function () use ($db, $scheduleKey, &$booking) {
            ParallelRequests::waitUntil(fn () => in_array($scheduleKey, ParallelRequests::advisoryKeys(granted: true, mode: 'ExclusiveLock'), true), 'the day off holds the schedule lock of Anna');

            [$booking] = ParallelRequests::run([anyStaffRaceRequest($this, "{$this->day} 10:00", '0671140001')], function () use ($db, $scheduleKey) {
                ParallelRequests::waitUntil(fn () => in_array($scheduleKey, ParallelRequests::advisoryKeys(granted: false), true), 'the booking waits for the schedule lock of Anna');
                $db->commit();
            });
        });

        // Без «вихідного» Анна (position 1) була б першою; після нього повторна перевірка під lock бачить закритий день.
        expect($exception['status'])->toBe(201)
            ->and($booking['status'])->toBe(201)
            ->and($booking['body']['data']['staff']['id'])->toBe($this->bohdana)
            ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->where('staff_id', $this->anna)->count())->toBe(0);
    });

    it('makes the day off wait for a booking in progress, so the master sees the booking on the new day off', function () {
        // Запис уже взяв спільні lock-и розкладу кандидатів до бар'єра — ексклюзивного дня останньої за staff_id.
        $dayKey = anyStaffDayKey($this, $this->lockOrder[1]);
        $scheduleKey = ParallelRequests::advisoryKey("{$this->a['tenant']}:{$this->anna}:schedule");
        $release = anyStaffBarrier($dayKey);
        $exception = null;

        [$booking] = ParallelRequests::run([anyStaffRaceRequest($this, "{$this->day} 10:00", '0671150001')], function () use ($dayKey, $scheduleKey, $release, &$exception) {
            ParallelRequests::waitUntil(fn () => anyStaffWaiting($dayKey) === 1
                && in_array($scheduleKey, ParallelRequests::advisoryKeys(granted: true, mode: 'ShareLock'), true), 'the booking holds the schedule locks and waits for the last day');

            [$exception] = ParallelRequests::run([annaDayOffRequest($this)], function () use ($scheduleKey, $release) {
                ParallelRequests::waitUntil(fn () => in_array($scheduleKey, ParallelRequests::advisoryKeys(granted: false), true), 'the day off waits for the schedule lock of Anna');
                $release();
            });
        });

        expect($booking['status'])->toBe(201)
            ->and($booking['body']['data']['staff']['id'])->toBe($this->anna)
            ->and($exception['status'])->toBe(201)
            ->and((int) Seed::db()->table('tenants')->where('id', $this->a['tenant'])->value('calendar_version'))->toBe(2);
    });
});

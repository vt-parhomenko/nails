<?php

use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\PublicApi;
use Tests\Support\Concurrency\ParallelRequests;
use Tests\Support\Schema\Seed;

/*
 * Гонки публічного запису (задача 1.1.6, «Готово, коли»; арх. 6.5, 6.6 «Гонка», 7.8): справді паралельні запити —
 * окремі процеси PHP зі своїми з'єднаннями (ParallelRequests). Процеси живуть у реальному часі, тож слот — на
 * найближчий вівторок щонайменше за два дні від сьогодні (у межах горизонту 60 днів).
 *
 * Бар'єр: тест тримає сесійний advisory-lock на той самий ключ майстер-день, що й запис (TenantLocks), дочікується,
 * поки обидва процеси стануть на ньому в чергу, і відпускає — так перетин транзакцій гарантований, а не випадковий.
 */

beforeEach(function () {
    $this->a = PublicApi::tenant();
    $this->day = CarbonImmutable::now(PublicApi::TZ)->addDays(2)->next(CarbonImmutable::TUESDAY);
});

/**
 * @param  array<string, mixed>  $body
 * @return array{method: string, uri: string, headers: array<string, string>, body: array<string, mixed>}
 */
function raceRequest(string $slug, array $body, ?string $key = null): array
{
    return [
        'method' => 'POST',
        'uri' => "/api/public/v1/{$slug}/bookings",
        'headers' => [EnsureIdempotency::HEADER => $key ?? PublicApi::key()],
        'body' => $body,
    ];
}

/**
 * Сесійний advisory-lock на ключ майстер-день (той самий текст ключа, що в TenantLocks::forBooking).
 *
 * @return Closure(): void відпускає бар'єр
 */
function holdStaffDayBarrier(string $tenantId, string $staffId, string $date): Closure
{
    $key = "{$tenantId}:{$staffId}:{$date}";
    DB::connection('pgsql_migrator')->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);

    return fn () => DB::connection('pgsql_migrator')->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
}

it('lets exactly one of two parallel bookings of the same slot through and answers the other 409 with alternatives', function () {
    $release = holdStaffDayBarrier($this->a['tenant'], $this->a['staff'], $this->day->toDateString());
    $local = $this->day->toDateString().' 10:00';

    $results = ParallelRequests::run([
        raceRequest($this->a['slug'], PublicApi::booking($this->a, $local, ['phone' => '0671111111'])),
        raceRequest($this->a['slug'], PublicApi::booking($this->a, $local, ['phone' => '0672222222'])),
    ], function () use ($release) {
        ParallelRequests::waitForLockWaiters(2);
        $release();
    });

    $statuses = array_column($results, 'status');
    sort($statuses);
    $conflict = collect($results)->firstWhere('status', 409);

    expect($statuses)->toBe([201, 409])
        ->and($conflict['body']['code'])->toBe('slot_taken')
        ->and($conflict['body']['alternatives'])->toHaveCount(3)
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(1)
        // Клієнт і згода переможеного запиту відкотилися разом із ним.
        ->and(Seed::db()->table('clients')->where('tenant_id', $this->a['tenant'])->count())->toBe(1)
        ->and(Seed::db()->table('client_consents')->where('tenant_id', $this->a['tenant'])->count())->toBe(1);
});

it('never double-books or fails with 500 when parallel bookings race without a barrier', function () {
    $hours = ['10:00', '12:00', '14:00'];

    foreach ($hours as $i => $hour) {
        $local = $this->day->toDateString().' '.$hour;
        $results = ParallelRequests::run([
            raceRequest($this->a['slug'], PublicApi::booking($this->a, $local, ['phone' => '06733300'.$i.'1'])),
            raceRequest($this->a['slug'], PublicApi::booking($this->a, $local, ['phone' => '06733300'.$i.'2'])),
        ]);

        $statuses = array_column($results, 'status');
        sort($statuses);

        expect($statuses)->toBe([201, 409]);
    }

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(count($hours));
});

it('makes a parallel repeat with the same key wait for the first request and return its response', function () {
    $release = holdStaffDayBarrier($this->a['tenant'], $this->a['staff'], $this->day->toDateString());
    $key = PublicApi::key();
    $body = PublicApi::booking($this->a, $this->day->toDateString().' 10:00');

    $results = ParallelRequests::run([
        raceRequest($this->a['slug'], $body, $key),
        raceRequest($this->a['slug'], $body, $key),
    ], function () use ($release) {
        // Перший стоїть на бар'єрі, другий — на рядку ключа, вставленому першим (FOR UPDATE).
        ParallelRequests::waitForLockWaiters(1);
        ParallelRequests::waitForLockWaiters(2, locktype: null);
        $release();
    });

    $replayed = array_map(fn (array $r) => $r['headers'][strtolower(EnsureIdempotency::REPLAYED_HEADER)] ?? null, $results);
    sort($replayed);

    expect(array_column($results, 'status'))->toBe([201, 201])
        ->and($results[0]['body'])->toEqual($results[1]['body'])
        ->and($replayed)->toBe([null, 'true'])
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(1);
});

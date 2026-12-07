<?php

use App\Modules\Scheduling\Availability\AvailabilityCache;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Кеш доступності (арх. 6.5; задача 1.2.4): ключ avail:{tenant}:{calendar_version}:{hash}, у сховищі — лише масиви,
 * вікна рахуються на початок наступної хвилини; повторна перевірка запису під lock кешу не використовує.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    config(['booking.availability_cache_ttl' => 300]);
    $this->a = PublicApi::tenant();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function cachedSlots(object $test): TestResponse
{
    return $test->getJson("/api/public/v1/{$test->a['slug']}/availability/slots?".http_build_query([
        'service' => $test->a['service'], 'date' => PublicApi::TUESDAY,
    ]))->assertOk();
}

/** Запис напряму в БД, без calendar_version++ — як дані, яких кеш ще не бачив. */
function bookBehindTheCache(object $test, string $time): void
{
    $start = CarbonImmutable::parse(PublicApi::TUESDAY." {$time}", PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment(
        $test->a['tenant'], $test->a['staff'], Seed::client($test->a['tenant']), $start->toIso8601String(), $start->addHour()->toIso8601String(),
    ));
}

it('serves the same windows while calendar_version is unchanged and recomputes after any change', function () {
    expect(cachedSlots($this)->json('data.slots'))->toHaveCount(9);

    bookBehindTheCache($this, '09:00');
    // Версія та сама — відповідь із кешу.
    expect(cachedSlots($this)->json('data.slots'))->toHaveCount(9);

    // Будь-яка зміна через Actions збільшує calendar_version у своїй транзакції — новий ключ.
    $this->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$this->a['slug']}/bookings", PublicApi::booking($this->a, PublicApi::TUESDAY.' 12:00'))
        ->assertCreated();

    $starts = array_column(cachedSlots($this)->json('data.slots'), 'start');

    expect($starts)->toHaveCount(7)
        ->not->toContain('2026-12-08T09:00:00+02:00')
        ->not->toContain('2026-12-08T12:00:00+02:00');
});

it('rechecks the slot without the cache under the lock', function () {
    expect(array_column(cachedSlots($this)->json('data.slots'), 'start'))->toContain('2026-12-08T10:00:00+02:00');

    // Кеш ще показує 10:00, але слот уже зайнято: запис перевіряє рушієм напряму й відповідає 409.
    bookBehindTheCache($this, '10:00');
    expect(array_column(cachedSlots($this)->json('data.slots'), 'start'))->toContain('2026-12-08T10:00:00+02:00');

    $this->withHeader('Idempotency-Key', PublicApi::key())
        ->postJson("/api/public/v1/{$this->a['slug']}/bookings", PublicApi::booking($this->a, PublicApi::TUESDAY.' 10:00'))
        ->assertConflict()
        ->assertJsonPath('code', 'slot_taken');
});

it('keeps plain arrays in the cache under a key with the tenant, the calendar version and the minute', function () {
    $query = new AvailabilityQuery($this->a['staff'], $this->a['service'], PublicApi::TUESDAY, PublicApi::TUESDAY, Audience::Client, CarbonImmutable::now()->addSeconds(10));

    $days = app(TenantDb::class)->run($this->a['tenant'], fn () => app(AvailabilityCache::class)->slots($query));
    $key = AvailabilityCache::key($this->a['tenant'], 0, $query->withNow(CarbonImmutable::parse('2026-12-07 06:01:00', 'UTC')));
    $stored = Cache::store()->get($key);

    expect($key)->toStartWith("avail:{$this->a['tenant']}:0:")
        ->and($stored)->toBeArray()
        // Лише скаляри й масиви: значення переживає JSON без втрат, а unserialize не створює об'єктів.
        ->and(json_decode(json_encode($stored, JSON_THROW_ON_ERROR), true))->toBe($stored)
        ->and(AvailabilityCache::decode($stored))->toEqual($days)
        ->and($days[0]->slots)->toHaveCount(9)
        ->and(AvailabilityCache::key($this->a['tenant'], 1, $query))->not->toBe(AvailabilityCache::key($this->a['tenant'], 0, $query));
});

it('keeps the reason of each staff window and the grid step in the cache (format 2)', function () {
    // Сітка слотів дня (задача 1.4.13) читає причину й крок саме з кешу: вони мають пережити сховище.
    Seed::db()->table('booking_rules')->where('tenant_id', $this->a['tenant'])->update(['min_lead_minutes' => 120, 'compaction_enabled' => true]);
    $query = new AvailabilityQuery($this->a['staff'], $this->a['service'], PublicApi::MONDAY, PublicApi::TUESDAY, Audience::Staff, CarbonImmutable::now());

    $days = app(TenantDb::class)->run($this->a['tenant'], fn () => app(AvailabilityCache::class)->slots($query));
    $stored = Cache::store()->get(AvailabilityCache::key($this->a['tenant'], 0, $query));
    $reasons = array_map(fn ($slot) => $slot->staff[0]->notOfferedReason?->value, $days[0]->slots);

    expect(AvailabilityCache::decode($stored))->toEqual($days)
        ->and(json_decode(json_encode($stored, JSON_THROW_ON_ERROR), true))->toBe($stored)
        ->and($days[0]->steps)->toBe([$this->a['staff'] => 60])
        // Понеділок 08:00, мінімальний час 2 год: 09:00 рано, далі три вікна клієнта, решта — ущільнення.
        ->and($reasons)->toBe(['min_lead', null, null, null, 'compaction', 'compaction', 'compaction', 'compaction', 'compaction'])
        // Формат входить у ключ: записи старого формату після оновлення не читаються.
        ->and(AvailabilityCache::FORMAT)->toBe(2);
});

it('rounds now up to the next minute so that a shown window still passes the lead time on the server', function () {
    expect(AvailabilityCache::nextMinute(CarbonImmutable::parse('2026-12-07 10:20:00', 'UTC'))->toIso8601String())->toBe('2026-12-07T10:20:00+00:00')
        ->and(AvailabilityCache::nextMinute(CarbonImmutable::parse('2026-12-07 10:20:01', 'UTC'))->toIso8601String())->toBe('2026-12-07T10:21:00+00:00')
        ->and(AvailabilityCache::nextMinute(CarbonImmutable::parse('2026-12-07 10:20:59.900', 'UTC'))->toIso8601String())->toBe('2026-12-07T10:21:00+00:00');
});

it('computes without the cache when the TTL is zero', function () {
    config(['booking.availability_cache_ttl' => 0]);

    expect(cachedSlots($this)->json('data.slots'))->toHaveCount(9);
    bookBehindTheCache($this, '09:00');
    expect(cachedSlots($this)->json('data.slots'))->toHaveCount(8);
});

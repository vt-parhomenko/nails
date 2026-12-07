<?php

use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Ідемпотентність публічного запису (задача 1.1.6, арх. 7.8): Idempotency-Key обов'язковий; повтор повертає
 * збережену відповідь, інше тіло з тим самим ключем — 422 idempotency_key_reuse; невдалий запит ключ не займає.
 * Паралельні запити з тим самим ключем — BookingRaceTest.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->a = PublicApi::tenant();
    config(['api.public.bookings_per_window' => 20]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 */
function postWithKey(object $test, string $slug, array $body, ?string $key): TestResponse
{
    $headers = $key === null ? [] : [EnsureIdempotency::HEADER => $key];

    return $test->postJson("/api/public/v1/{$slug}/bookings", $body, $headers);
}

it('returns the stored response to a repeat with the same key and body without booking twice', function () {
    $key = PublicApi::key();
    $body = PublicApi::booking($this->a);

    $first = postWithKey($this, $this->a['slug'], $body, $key)->assertCreated();
    // Віджет Turnstile міг оновити токен: на відбиток запиту він не впливає.
    $repeat = postWithKey($this, $this->a['slug'], array_replace($body, ['turnstile_token' => 'refreshed']), $key)
        ->assertCreated()
        ->assertHeader(EnsureIdempotency::REPLAYED_HEADER, 'true');

    expect($repeat->json())->toEqual($first->json())
        ->and($first->headers->has(EnsureIdempotency::REPLAYED_HEADER))->toBeFalse()
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(1)
        ->and(Seed::db()->table('idempotency_keys')->where('tenant_id', $this->a['tenant'])->sole())->toMatchObject([
            'scope' => 'public_booking', 'key' => $key, 'status' => 'completed', 'response_status' => 201,
        ]);

    // Повтор не доходить до Turnstile: одноразовий токен перевірено лише раз.
    Http::assertSentCount(1);
});

it('rejects the same key with another body as idempotency_key_reuse', function () {
    $key = PublicApi::key();

    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a), $key)->assertCreated();

    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a, PublicApi::TUESDAY.' 12:00'), $key)
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'idempotency_key_reuse')
        ->assertJsonPath('title', __('problems.idempotency_key_reuse'));

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(1);
});

it('requires a UUID Idempotency-Key and writes nothing without it', function (?string $key) {
    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a), $key)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.idempotency_key.0', __('validation.custom.idempotency_key.uuid', ['header' => 'Idempotency-Key']));

    expect(Seed::db()->table('appointments')->count() + Seed::db()->table('idempotency_keys')->count())->toBe(0);
    Http::assertNothingSent();
})->with([null, 'not-a-uuid', '']);

it('does not keep the key of a failed request, so it can be retried with another body', function () {
    $key = PublicApi::key();
    $client = Seed::client($this->a['tenant']);
    $start = CarbonImmutable::parse(PublicApi::TUESDAY.' 10:00', PublicApi::TZ);
    Seed::db()->table('appointments')->insert(Seed::appointment($this->a['tenant'], $this->a['staff'], $client, $start->toIso8601String(), $start->addHour()->toIso8601String()));

    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a), $key)->assertConflict();
    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a, PublicApi::TUESDAY.' 11:00'), $key)->assertCreated();

    expect(Seed::db()->table('idempotency_keys')->where('tenant_id', $this->a['tenant'])->sole()->status)->toBe('completed');
});

it('treats an expired key as a new one', function () {
    $key = PublicApi::key();

    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a), $key)->assertCreated();
    // Час БД, а не тестовий «зараз» Carbon: строк ключа порівнює PostgreSQL.
    Seed::db()->table('idempotency_keys')->where('key', $key)->update(['expires_at' => Seed::db()->raw("now() - interval '1 minute'")]);

    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a, PublicApi::TUESDAY.' 12:00'), $key)
        ->assertCreated()
        ->assertJsonPath('data.starts_at', '2026-12-08T12:00:00+02:00');

    expect(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->count())->toBe(2)
        ->and(Seed::db()->table('idempotency_keys')->where('key', $key)->count())->toBe(1);
});

it('scopes keys to the tenant', function () {
    $b = PublicApi::tenant();
    $key = PublicApi::key();

    postWithKey($this, $this->a['slug'], PublicApi::booking($this->a), $key)->assertCreated();
    postWithKey($this, $b['slug'], PublicApi::booking($b), $key)->assertCreated()->assertHeaderMissing(EnsureIdempotency::REPLAYED_HEADER);

    expect(Seed::db()->table('appointments')->where('tenant_id', $b['tenant'])->count())->toBe(1)
        ->and(Seed::db()->table('idempotency_keys')->where('key', $key)->count())->toBe(2);
});

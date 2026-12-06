<?php

use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Cache-Control: no-store на кожній відповіді публічного API (арх. 7.13): не лише на GET, а й на 201 POST bookings
 * (там секретний manage_url), на повторі за Idempotency-Key і на problem-відповідях, зокрема на 404 від tenant.slug.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();
    $this->a = PublicApi::tenant();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 */
function postPublicBooking(object $test, string $slug, array $body, ?string $key = null): TestResponse
{
    return $test->postJson("/api/public/v1/{$slug}/bookings", $body, [EnsureIdempotency::HEADER => $key ?? PublicApi::key()]);
}

function expectNoStore(TestResponse $response): void
{
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('public');
}

it('marks the created booking and its idempotent replay as no-store', function () {
    $key = PublicApi::key();
    $body = PublicApi::booking($this->a);

    $created = postPublicBooking($this, $this->a['slug'], $body, $key)->assertCreated();
    $replayed = postPublicBooking($this, $this->a['slug'], $body, $key)->assertCreated()->assertHeader(EnsureIdempotency::REPLAYED_HEADER, 'true');

    expect($created->json('data.manage_url'))->toBeString();
    expectNoStore($created);
    expectNoStore($replayed);
});

it('marks the problem responses of the public API as no-store', function (Closure $request, int $status) {
    $response = $request($this)->assertStatus($status);

    expect($response->headers->get('Content-Type'))->toBe('application/problem+json');
    expectNoStore($response);
})->with([
    'unknown slug, GET' => [fn (object $test) => $test->getJson('/api/public/v1/nobody-here/consent'), 404],
    'path outside the routes' => [fn (object $test) => $test->getJson("/api/public/v1/{$test->a['slug']}/nothing-here"), 404],
    'wrong method' => [fn (object $test) => $test->getJson("/api/public/v1/{$test->a['slug']}/bookings"), 405],
    'unknown slug, POST' => [fn (object $test) => postPublicBooking($test, 'nobody-here', PublicApi::booking($test->a)), 404],
    'validation' => [fn (object $test) => postPublicBooking($test, $test->a['slug'], []), 422],
    'missing idempotency key' => [fn (object $test) => $test->postJson("/api/public/v1/{$test->a['slug']}/bookings", PublicApi::booking($test->a)), 422],
    'slot taken' => [function (object $test) {
        $start = CarbonImmutable::parse(PublicApi::TUESDAY.' 10:00', PublicApi::TZ);
        Seed::db()->table('appointments')->insert(Seed::appointment(
            $test->a['tenant'], $test->a['staff'], Seed::client($test->a['tenant']), $start->toIso8601String(), $start->addHour()->toIso8601String(),
        ));

        return postPublicBooking($test, $test->a['slug'], PublicApi::booking($test->a));
    }, 409],
    'rate limited' => [function (object $test) {
        config(['api.public.bookings_per_window' => 1]);
        postPublicBooking($test, $test->a['slug'], []);

        return postPublicBooking($test, $test->a['slug'], []);
    }, 429],
]);

it('keeps no-store on the public reads', function () {
    expectNoStore($this->getJson("/api/public/v1/{$this->a['slug']}/consent")->assertOk());
    expectNoStore($this->getJson("/api/public/v1/{$this->a['slug']}/availability/slots?".http_build_query([
        'service' => $this->a['service'], 'date' => PublicApi::TUESDAY,
    ]))->assertOk());
});

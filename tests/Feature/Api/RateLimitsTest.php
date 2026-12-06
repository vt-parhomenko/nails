<?php

use App\Platform\Http\RateLimits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;

/*
 * Ліміти арх. 7.10 (задача 1.2.7, App\Platform\Http\RateLimits) спрацьовують на стартових порогах config/api.php.
 * Ліміти публічного читання й 5/10 хв на IP для запису — BookingTest і AvailabilityTest (1.1.6), входу — AuthTokenTest.
 */

function assertThrottled(TestResponse $response): void
{
    $response->assertTooManyRequests()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'too_many_requests');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
}

it('allows 300 master API requests a minute per token', function () {
    $member = MasterApi::member();
    $token = MasterApi::token($member['user'], $member['tenant']);
    $other = MasterApi::token($member['user'], $member['tenant'], deviceId: 'device-2');

    for ($i = 1; $i <= 300; $i++) {
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    }

    $this->app['auth']->forgetGuards();
    assertThrottled($this->withToken($token)->getJson('/api/v1/me'));

    // Ліміт — на токен: інший пристрій того самого майстра працює далі.
    $this->app['auth']->forgetGuards();
    $this->withToken($other)->getJson('/api/v1/me')->assertOk();

    $this->travel(61)->seconds();
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/me')->assertOk();
});

it('covers every token route, logout included', function () {
    config(['api.staff.requests_per_minute' => 1]);
    $member = MasterApi::member();
    $token = MasterApi::token($member['user'], $member['tenant']);

    $this->withToken($token)->getJson('/api/v1/calendar?from=2026-12-07&to=2026-12-07')->assertOk();
    $this->app['auth']->forgetGuards();
    assertThrottled($this->withToken($token)->postJson('/api/v1/auth/logout'));
});

describe('public bookings per phone', function () {
    beforeEach(function () {
        CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
        PublicApi::fakeTurnstile();
        // Ліміт на IP (5/10 хв) тут не заважає: перевіряється саме ліміт на телефон.
        config(['api.public.bookings_per_window' => 100]);
        $this->fixture = PublicApi::tenant();
    });

    afterEach(function () {
        CarbonImmutable::setTestNow();
    });

    $book = function (object $test, string $time, string $phone = '067 123 45 67', ?string $key = null): TestResponse {
        return $test->withHeader('Idempotency-Key', $key ?? PublicApi::key())->postJson(
            "/api/public/v1/{$test->fixture['slug']}/bookings",
            PublicApi::booking($test->fixture, PublicApi::TUESDAY.' '.$time, ['phone' => $phone]),
        );
    };

    it('allows three created bookings an hour per phone in any spelling', function () use ($book) {
        $book($this, '09:00', '+380671234567')->assertCreated();
        $book($this, '10:00', '0671234567')->assertCreated();
        $book($this, '11:00', '380 67 123 45 67')->assertCreated();

        assertThrottled($book($this, '12:00', '067-123-45-67'));
        $book($this, '12:00', '050 765 43 21')->assertCreated();

        $this->travel(61)->minutes();
        $book($this, '13:00')->assertCreated();
    });

    it('counts neither failed attempts nor replays', function () use ($book) {
        $key = PublicApi::key();
        $book($this, '09:00', key: $key)->assertCreated();
        $book($this, '09:00', key: $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $book($this, '09:00', key: $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $book($this, '09:00')->assertConflict();
        $book($this, '09:00')->assertConflict();
        $book($this, '09:00')->assertConflict();

        $book($this, '10:00')->assertCreated();
        $book($this, '11:00')->assertCreated();
        assertThrottled($book($this, '12:00'));
    });
});

it('allows 30 manage-link requests a minute per IP', function () {
    Route::middleware(['api', 'throttle:'.RateLimits::PUBLIC_MANAGE])->get('/api/public/v1/b/{code}/_probe', fn () => response()->noContent());

    for ($i = 1; $i <= 30; $i++) {
        $this->getJson('/api/public/v1/b/code'.$i.'/_probe')->assertNoContent();
    }

    // Перебір кодів упирається в ліміт на IP, а не на код.
    assertThrottled($this->getJson('/api/public/v1/b/another/_probe'));
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/public/v1/b/another/_probe')->assertNoContent();
});

it('allows an OTP once a minute and five times an hour per phone and 20 an hour per IP', function () {
    Route::middleware(['api', 'throttle:'.RateLimits::AUTH_OTP])->post('/api/v1/_probe/otp', fn () => response()->noContent(202));
    $otp = fn (string $phone, string $ip = '198.51.100.1') => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/_probe/otp', ['phone' => $phone]);

    $otp('+380671234567')->assertAccepted();
    assertThrottled($otp('067 123 45 67', '198.51.100.2'));
    $otp('+380501234567')->assertAccepted();

    for ($i = 2; $i <= 5; $i++) {
        $this->travel(61)->seconds();
        $otp('+380671234567', "198.51.100.1{$i}")->assertAccepted();
    }

    $this->travel(61)->seconds();
    assertThrottled($otp('+380671234567', '198.51.100.99'));

    // 20 на IP за годину, хай би й з різними номерами.
    $this->travel(2)->hours();

    for ($i = 1; $i <= 20; $i++) {
        $otp('+38067'.(1_000_000 + $i))->assertAccepted();
    }

    assertThrottled($otp('+380639999999'));
});

it('allows 20 agent turns a minute per user', function () {
    Route::middleware(['api', 'auth:sanctum', 'abilities:staff', 'throttle:'.RateLimits::AGENT_TURNS])
        ->post('/api/v1/_probe/turns', fn () => response()->noContent(202));
    $a = MasterApi::member();
    $b = MasterApi::member();
    $tokenA = MasterApi::token($a['user'], $a['tenant']);
    $secondDeviceA = MasterApi::token($a['user'], $a['tenant'], deviceId: 'device-2');
    $tokenB = MasterApi::token($b['user'], $b['tenant']);

    for ($i = 1; $i <= 20; $i++) {
        $this->app['auth']->forgetGuards();
        $this->withToken($i % 2 === 0 ? $tokenA : $secondDeviceA)->postJson('/api/v1/_probe/turns')->assertAccepted();
    }

    $this->app['auth']->forgetGuards();
    assertThrottled($this->withToken($tokenA)->postJson('/api/v1/_probe/turns'));
    $this->app['auth']->forgetGuards();
    $this->withToken($tokenB)->postJson('/api/v1/_probe/turns')->assertAccepted();
});

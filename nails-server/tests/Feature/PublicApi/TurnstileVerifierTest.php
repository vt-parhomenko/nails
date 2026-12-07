<?php

use App\Platform\Security\Turnstile\TurnstileVerdict;
use App\Platform\Security\Turnstile\TurnstileVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
 * Серверна перевірка Turnstile (задача 1.1.6, арх. 7.9): success, hostname і action справжнього ключа; відповідь
 * тестового ключа Cloudflare — лише з allow_test_keys; недоступний siteverify — Unavailable.
 */

/**
 * @param  array<string, mixed>|Closure  $response
 */
function fakeSiteverify(array|Closure $response, int $status = 200): void
{
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake([TurnstileVerifier::SITEVERIFY_URL => $response instanceof Closure ? $response : Http::response($response, $status)]);
}

function verifyToken(string $token = 'token', string $action = 'booking'): TurnstileVerdict
{
    return app(TurnstileVerifier::class)->verify($token, $action, '203.0.113.7', '0b7c1f9e-6d1a-4c55-9a0e-0d6f3f1b2c3d');
}

it('passes a real-key token issued for our hostname and action and sends the idempotency key', function () {
    fakeSiteverify(['success' => true, 'hostname' => 'example.ua', 'action' => 'booking', 'error-codes' => []]);

    expect(verifyToken())->toBe(TurnstileVerdict::Passed);

    Http::assertSent(fn (HttpRequest $request) => $request->isForm()
        && $request['secret'] === config('services.turnstile.secret_key')
        && $request['response'] === 'token'
        && $request['remoteip'] === '203.0.113.7'
        && $request['idempotency_key'] === '0b7c1f9e-6d1a-4c55-9a0e-0d6f3f1b2c3d');
});

it('rejects a token for another hostname or action and an unsuccessful verification', function (array $response) {
    fakeSiteverify($response);

    expect(verifyToken())->toBe(TurnstileVerdict::Rejected);
})->with([
    'other hostname' => [['success' => true, 'hostname' => 'evil.example', 'action' => 'booking']],
    'other action' => [['success' => true, 'hostname' => 'example.ua', 'action' => 'login']],
    'no action' => [['success' => true, 'hostname' => 'example.ua']],
    'failed' => [['success' => false, 'error-codes' => ['timeout-or-duplicate']]],
]);

it('accepts the answer of a Cloudflare testing key only when test keys are allowed', function () {
    fakeSiteverify(['success' => true, 'hostname' => 'example.com', 'metadata' => ['result_with_testing_key' => true]]);

    expect(verifyToken())->toBe(TurnstileVerdict::Passed);

    config(['services.turnstile.allow_test_keys' => false]);

    expect(verifyToken())->toBe(TurnstileVerdict::Rejected);
});

it('rejects empty and oversized tokens without calling Cloudflare', function (string $token) {
    fakeSiteverify(['success' => true]);

    expect(verifyToken($token))->toBe(TurnstileVerdict::Rejected);
    Http::assertNothingSent();
})->with(['', str_repeat('a', TurnstileVerifier::MAX_TOKEN_LENGTH + 1)]);

it('reports Cloudflare errors, timeouts and a missing secret as unavailable', function () {
    fakeSiteverify(['error' => 'internal'], 500);
    expect(verifyToken())->toBe(TurnstileVerdict::Unavailable);

    fakeSiteverify(fn () => throw new ConnectionException('timeout'));
    expect(verifyToken())->toBe(TurnstileVerdict::Unavailable);

    config(['services.turnstile.secret_key' => null]);
    expect(verifyToken())->toBe(TurnstileVerdict::Unavailable);
});

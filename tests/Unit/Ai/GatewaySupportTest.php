<?php

use App\Modules\Ai\Data\RequestPlan;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Support\RequestParams;
use App\Modules\Ai\Support\RetryPolicy;
use App\Modules\Ai\Support\TenantHash;
use App\Modules\Ai\Support\UsdMicros;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;

/*
 * Допоміжні частини шлюзу OpenRouter (задача 1.5.2): долари JSON → мікродолари без float-арифметики, HMAC тенанта в полі
 * user, заборона параметрів семплінгу в ролях, що саме повторюється (арх. 8.2), тіло запиту плану.
 */

it('converts JSON dollars into micro dollars rounding up', function (mixed $json, ?int $micros) {
    expect(UsdMicros::fromJson($json))->toBe($micros);
})->with([
    [0.0012, 1_200],
    [7.5e-6, 8],
    [0.000508, 508],
    [25.5, 25_500_000],
    [3, 3_000_000],
    ['0.0000611111111111', 62],
    ['1e-7', 1],
    [0, 0],
    [0.0, 0],
    [-1, null],
    ['abc', null],
    [null, null],
]);

it('hashes the tenant into a stable user id without the tenant id', function () {
    $hash = TenantHash::of('01a24d00-0000-7000-8000-000000000001');

    expect($hash)->toBe(TenantHash::of('01a24d00-0000-7000-8000-000000000001'))
        ->and($hash)->not->toBe(TenantHash::of('01a24d00-0000-7000-8000-000000000002'))
        ->and($hash)->toMatch('/^t_[0-9a-f]{32}$/')
        ->and($hash)->not->toContain('01a24d00');
});

it('refuses a role config with sampling parameters', function () {
    config(['ai.roles.master_agent.optional' => ['reasoning', 'temperature']]);

    expect(fn () => RequestParams::roleConfig(AiRole::MasterAgent))->toThrow(InvalidArgumentException::class, 'temperature');
});

it('retries only connection errors, 5xx and 429', function (Throwable $exception, bool $retryable) {
    expect(RetryPolicy::retryable($exception))->toBe($retryable);
})->with(function () {
    $http = fn (int $status) => new RequestException(new Response(new PsrResponse($status, [], '{}')));

    return [
        'connection' => [new ConnectionException('cURL error 28'), true],
        'overloaded' => [new ProviderOverloadedException('503'), true],
        'rate limited' => [new RateLimitedException('429'), true],
        'http 500' => [$http(500), true],
        'http 429' => [$http(429), true],
        'http 400' => [$http(400), false],
        'http 403' => [$http(403), false],
        'http 404' => [$http(404), false],
        'credits 402' => [new InsufficientCreditsException('402'), false],
        'runtime' => [new RuntimeException('x'), false],
    ];
});

it('builds the OpenRouter body of a plan', function () {
    $plan = new RequestPlan(AiRole::GuardS1, ['openai/gpt-6-luna', 'google/gemma-4-31b-it'], ['response_format', 'structured_outputs', 'max_completion_tokens', 'seed'], 'max_completion_tokens', 300, null, 7, ['prompt' => '2', 'completion' => '10']);

    expect($plan->body('t_hash', null))->toBe([
        'models' => ['openai/gpt-6-luna', 'google/gemma-4-31b-it'],
        'provider' => ['zdr' => true, 'data_collection' => 'deny', 'require_parameters' => true, 'allow_fallbacks' => true, 'max_price' => ['prompt' => '2', 'completion' => '10']],
        'user' => 't_hash',
        'max_completion_tokens' => 300,
        'seed' => 7,
    ]);
});

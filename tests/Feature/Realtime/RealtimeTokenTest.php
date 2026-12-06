<?php

use App\Platform\Realtime\MercureTokens;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * POST /api/v1/realtime/token (задача 1.2.11; арх. 5.6, 7.3, 7.7): JWT підписника Mercure 1.x на 1 год лише з
 * дозволеними топіками — свій топік користувача й майстри за Member::staffScope(); вимкнений майстер і призупинений
 * тенант токена не отримують (tenant.token).
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:00:00', 'UTC'));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function rtTokenRequest(object $test, array $member): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken(MasterApi::token($member['user'], $member['tenant']))->postJson('/api/v1/realtime/token');
}

/**
 * Заголовок і claims JWT; підпис перевіряється ключем підписника (і не сходиться з ключем видавця).
 *
 * @return array{header: array<string, mixed>, claims: array<string, mixed>}
 */
function rtDecode(string $jwt): array
{
    [$header, $payload, $signature] = explode('.', $jwt);
    $decode = fn (string $part): array => json_decode(base64_decode(strtr($part, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
    $sign = fn (string $key): string => rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$payload}", $key, true)), '+/', '-_'), '=');

    expect($signature)->toBe($sign((string) config('realtime.subscriber_key')))
        ->and($signature)->not->toBe($sign((string) config('realtime.publisher_key')));

    return ['header' => $decode($header), 'claims' => $decode($payload)];
}

it('issues an hour-long RFC 9068 subscriber token for the own user topic and all staff of the tenant to an owner', function () {
    $owner = MasterApi::member('owner', ['mode' => 'studio']);
    $base = "https://example.ua/rt/t/{$owner['tenant']}";

    $response = rtTokenRequest($this, $owner)
        ->assertCreated()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_at', '2026-12-07T13:00:00+02:00')
        ->assertJsonPath('data.topics', [
            ['match' => "{$base}/u/{$owner['user']}", 'match_type' => 'exact'],
            ['match' => "{$base}/s/:staff", 'match_type' => 'urlpattern'],
        ]);

    expect($response->json('data.subscribe_url'))->toBe('https://api.example.ua/.well-known/mercure'
        .'?match='.rawurlencode("{$base}/u/{$owner['user']}")
        .'&match_urlpattern='.rawurlencode("{$base}/s/:staff"));

    $token = rtDecode($response->json('data.token'));

    expect($token['header'])->toBe(['alg' => 'HS256', 'typ' => 'at+jwt'])
        ->and($token['claims'])->toMatchArray([
            'iss' => 'https://example.ua',
            'sub' => $owner['user'],
            'client_id' => 'https://example.ua',
            'aud' => 'https://api.example.ua/.well-known/mercure',
            'iat' => CarbonImmutable::now()->getTimestamp(),
            'exp' => CarbonImmutable::now()->addHour()->getTimestamp(),
            'authorization_details' => [[
                'type' => MercureTokens::AUTHORIZATION_DETAIL_TYPE,
                'actions' => ['subscribe'],
                'topics' => [
                    ['match' => "{$base}/u/{$owner['user']}", 'match_type' => 'exact'],
                    ['match' => "{$base}/s/:staff", 'match_type' => 'urlpattern'],
                ],
            ]],
        ])
        ->and($token['claims']['jti'])->toMatch('/^urn:uuid:[0-9a-f-]{36}$/');
});

it('limits a studio master to the own user and staff topics', function () {
    $owner = MasterApi::member('owner', ['mode' => 'studio']);
    $master = MasterApi::member('master', tenantId: $owner['tenant'], name: 'Марія');
    $base = "https://example.ua/rt/t/{$owner['tenant']}";

    $response = rtTokenRequest($this, $master)->assertCreated()
        ->assertJsonPath('data.topics', [
            ['match' => "{$base}/u/{$master['user']}", 'match_type' => 'exact'],
            ['match' => "{$base}/s/{$master['staff']}", 'match_type' => 'exact'],
        ]);

    $claims = rtDecode($response->json('data.token'))['claims'];

    expect($claims['authorization_details'][0]['topics'])->toBe([
        ['match' => "{$base}/u/{$master['user']}", 'match_type' => 'exact'],
        ['match' => "{$base}/s/{$master['staff']}", 'match_type' => 'exact'],
    ])
        ->and($response->getContent())->not->toContain($owner['staff'])
        ->and($response->getContent())->not->toContain($owner['user']);
});

it('scopes the topics to the tenant of the API token, not to another tenant of the same user', function () {
    $a = MasterApi::member();
    $tenantB = Seed::tenant();
    Seed::membership($tenantB, $a['user'], Seed::staff($tenantB, $a['user']));

    $response = rtTokenRequest($this, ['user' => $a['user'], 'tenant' => $tenantB])->assertCreated();

    expect(array_column($response->json('data.topics'), 'match'))
        ->each->toStartWith("https://example.ua/rt/t/{$tenantB}/")
        ->and($response->getContent())->not->toContain($a['tenant']);
});

it('gives no token to a disabled master, a suspended tenant or a request without a token', function () {
    $owner = MasterApi::member('owner', ['mode' => 'studio']);
    $master = MasterApi::member('master', tenantId: $owner['tenant'], name: 'Марія');

    $this->postJson('/api/v1/realtime/token', [], ['X-App-Version' => '1'])->assertUnauthorized();

    Seed::db()->table('staff')->where('id', $master['staff'])->update(['is_active' => false]);
    rtTokenRequest($this, $master)->assertForbidden();

    Seed::db()->table('tenants')->where('id', $owner['tenant'])->update(['status' => 'suspended']);
    rtTokenRequest($this, $owner)->assertForbidden()->assertJsonPath('code', 'tenant_suspended');
});

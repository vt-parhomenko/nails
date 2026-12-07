<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * idempotent:{scope} в API майстра (задача 1.2.7, арх. 7.8): той самий EnsureIdempotency, що й на публічному записі
 * (IdempotencyTest), у транзакції tenant.token. Маршрутів майстра зі створенням даних ще немає (запис майстром —
 * 1.2.5, розмови — етап 2, агент — 1.5), тож тут — пробний маршрут із тими самими middleware.
 */

beforeEach(function () {
    config(['probe.status' => 201]);

    Route::middleware(['api', 'api.version', 'auth:sanctum', 'abilities:staff', 'tenant.token', 'idempotent:probe'])
        ->post('/api/v1/_probe/things', fn () => response()->json(['data' => ['id' => (string) Str::uuid()]], config('probe.status')));

    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Ірина');
});

function postThing(object $test, string $token, string $key, array $body = ['name' => 'x']): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/_probe/things', $body);
}

it('replays the stored response to the same member and the same body', function () {
    $token = MasterApi::token($this->owner['user'], $this->owner['tenant']);
    $key = (string) Str::uuid();

    $first = postThing($this, $token, $key)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

    postThing($this, $token, $key)
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertExactJson($first->json());

    // Новий вхід (інший токен) того самого учасника — той самий актор.
    postThing($this, MasterApi::token($this->owner['user'], $this->owner['tenant'], deviceId: 'device-2'), $key)
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true');

    postThing($this, $token, $key, ['name' => 'y'])->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reuse');

    expect(Seed::db()->table('idempotency_keys')->where('tenant_id', $this->owner['tenant'])->where('scope', 'probe')->count())->toBe(1);
});

it('does not hand one studio member the response stored for another', function () {
    $key = (string) Str::uuid();

    postThing($this, MasterApi::token($this->owner['user'], $this->owner['tenant']), $key)->assertCreated();

    postThing($this, MasterApi::token($this->master['user'], $this->master['tenant']), $key)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'idempotency_key_reuse');
});

it('keeps keys of different tenants apart', function () {
    $other = MasterApi::member();
    $key = (string) Str::uuid();

    $a = postThing($this, MasterApi::token($this->owner['user'], $this->owner['tenant']), $key)->assertCreated();
    $b = postThing($this, MasterApi::token($other['user'], $other['tenant']), $key)
        ->assertCreated()
        ->assertHeaderMissing('Idempotent-Replayed');

    expect($b->json('data.id'))->not->toBe($a->json('data.id'));
});

it('requires a UUID key and does not keep the key of a failed request', function () {
    $token = MasterApi::token($this->owner['user'], $this->owner['tenant']);

    $this->withToken($token)->postJson('/api/v1/_probe/things', ['name' => 'x'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['idempotency_key']]);

    $key = (string) Str::uuid();
    config(['probe.status' => 409]);
    postThing($this, $token, $key)->assertConflict();

    config(['probe.status' => 201]);
    postThing($this, $token, $key)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
});

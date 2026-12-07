<?php

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Isolation\IsolationProbes;
use Tests\Support\Isolation\IsolationRequests;
use Tests\Support\Isolation\TenantFixture;
use Tests\Support\OpenApi\OpenApiContract;

/*
 * Відповіді API — такі, як описує закомічений openapi/openapi.json (критерій 3 розділу 1 плану; зауваження приймання
 * 1.3–1.5.1). Джоб openapi звіряє лише згенерований файл із закоміченим, а тут кожна JSON-відповідь матриці
 * IsolationProbes (кожен маршрут, свої дані й чужі id) і відповіді з розширеннями problem проходять крізь схему
 * контракту: тип кожного поля, обов'язкові ключі, ключі поза контрактом і задокументовані статуси.
 */

beforeEach(function () {
    $this->withoutVite();
    $this->a = TenantFixture::create($this, 'A');
    $this->b = TenantFixture::create($this, 'B');
});

/**
 * @return list<string>
 */
function contractProblems(TestResponse $response, string $route): array
{
    return OpenApiContract::problems($route, $response->getStatusCode(), $response->headers->get('Content-Type'), (string) $response->getContent());
}

it('answers every JSON probe of the isolation matrix as openapi.json describes', function () {
    $problems = [];
    $checked = 0;

    foreach (IsolationProbes::between($this->a, $this->b) as $probe) {
        // Вебхуки каналів (2.1.1, арх. 7.6) — не API майстра: їх формат задає канал, а не openapi.json.
        if ($probe->html || str_starts_with($probe->route, 'POST webhooks/')) {
            continue;
        }

        $response = IsolationRequests::send($this, $probe, $this->a);
        array_push($problems, ...contractProblems($response, $probe->route));
        $checked++;
    }

    expect(array_values(array_unique($problems)))->toBe([])
        ->and($checked)->toBeGreaterThan(100);
});

it('describes the problem extensions and the error statuses the API really returns', function () {
    $a = $this->a;
    $owner = function (string $method, string $uri, array $body = [], array $headers = []) use ($a): TestResponse {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        return $this->withToken($a->ownerToken)->withHeaders($headers)->json($method, $uri, $body);
    };
    $responses = [];

    // 409 slot_taken з alternatives: час запису власниці.
    $start = $owner('GET', "/api/v1/appointments/{$a->ownerAppointment}")->assertOk()->json('data.starts_at');
    $responses['POST api/v1/appointments'] = $owner('POST', '/api/v1/appointments', [
        'client_id' => $a->client, 'service_id' => $a->manicure, 'start' => $start,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('code', 'slot_taken');

    // 422 invalid_status_transition з appointment_status: «не прийшов» до початку запису.
    $responses['POST api/v1/appointments/{}/no-show'] = $owner('POST', "/api/v1/appointments/{$a->ownerAppointment}/no-show")
        ->assertStatus(422)->assertJsonPath('code', 'invalid_status_transition');

    // 409 service_in_use з combos: манікюр — у комбо фікстури.
    $responses['DELETE api/v1/services/{}'] = $owner('DELETE', "/api/v1/services/{$a->manicure}")
        ->assertStatus(409)->assertJsonPath('code', 'service_in_use');

    // 422 при повторному роз'єднанні склейки.
    $owner('POST', "/api/v1/client-merges/{$a->merge}/revert")->assertOk();
    $responses['POST api/v1/client-merges/{}/revert'] = $owner('POST', "/api/v1/client-merges/{$a->merge}/revert")
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    // 426 app_update_required з min_app_version.
    $responses['GET api/v1/me'] = $owner('GET', '/api/v1/me', headers: ['X-App-Version' => '0'])
        ->assertStatus(426)->assertJsonPath('code', 'app_update_required');

    // 422 channel_unavailable з channel і reason: відповідь клієнтці через SMS, якого ще немає (задача 2.1.3).
    $responses['POST api/v1/conversations/{}/messages'] = $owner('POST', "/api/v1/conversations/{$a->conversation}/messages", [
        'text' => 'Добрий день!', 'channel' => 'sms',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422)->assertJsonPath('code', 'channel_unavailable')->assertJsonPath('reason', 'not_connected');

    // 422 contact_master з contacts: клієнт із чорного списку записується сам.
    $phone = $owner('GET', "/api/v1/clients/{$a->client}")->assertOk()->json('data.phone');
    $owner('POST', "/api/v1/clients/{$a->client}/block", ['reason' => 'Не приходить'])->assertOk();
    app('auth')->forgetGuards();
    $this->flushHeaders();
    PublicApi::fakeTurnstile();
    $responses['POST api/public/v1/{}/bookings'] = $this->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/public/v1/{$a->slug}/bookings", [
            'service_id' => $a->manicure,
            'staff_id' => $a->owner['staff'],
            'start' => $a->at(2, '15:00'),
            'name' => 'Ірина',
            'phone' => $phone,
            'consent' => ['document_version' => PublicApi::CONSENT_VERSION],
            'src' => 'link',
            'turnstile_token' => PublicApi::TOKEN,
        ])->assertStatus(422)->assertJsonPath('code', 'contact_master');

    $problems = [];

    foreach ($responses as $route => $response) {
        array_push($problems, ...contractProblems($response, $route));
    }

    expect($problems)->toBe([]);
});

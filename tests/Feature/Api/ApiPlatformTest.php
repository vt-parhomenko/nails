<?php

use App\Modules\Identity\Support\LoginCodes;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api\MasterApi;

/*
 * Спільне для API (задача 1.1.8, арх. 7.1, 7.11): X-App-Version + 426 і помилки application/problem+json.
 */

beforeEach(function () {
    config(['api.min_app_version' => 5]);
    $this->member = MasterApi::member();
});

it('answers 426 with the minimum version to builds older than the minimum', function () {
    $this->withToken(MasterApi::token($this->member['user'], $this->member['tenant']))
        ->getJson('/api/v1/me', ['X-App-Version' => '4'])
        ->assertStatus(426)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson([
            'type' => 'about:blank',
            'title' => 'Ця версія застосунку застаріла. Оновіть застосунок.',
            'status' => 426,
            'code' => 'app_update_required',
            'min_app_version' => 5,
        ]);
});

it('lets current, newer and unversioned clients through', function (?string $version) {
    $headers = $version === null ? [] : ['X-App-Version' => $version];

    $this->withToken(MasterApi::token($this->member['user'], $this->member['tenant']))
        ->getJson('/api/v1/me', $headers)
        ->assertOk();
})->with([
    'minimum' => '5',
    'newer' => '42',
    'no header (web, curl)' => null,
    'not a number' => 'debug',
]);

it('checks the version before authentication', function () {
    $expired = MasterApi::token($this->member['user'], $this->member['tenant'], '-1 day');

    $this->withToken($expired)->getJson('/api/v1/me', ['X-App-Version' => '1'])
        ->assertStatus(426)->assertJsonPath('code', 'app_update_required');
});

it('checks the version on the login endpoint too', function () {
    $code = app(LoginCodes::class)->issue($this->member['phone']);

    $this->postJson('/api/v1/auth/token', [
        'phone' => $this->member['phone'], 'code' => $code, 'device_id' => 'd', 'device_name' => 'n',
    ], ['X-App-Version' => '3'])->assertStatus(426);

    // Код не витрачено: перевірка версії відбулася до входу.
    expect(app(LoginCodes::class)->verify($this->member['phone'], $code))->toBeTrue();
});

it('renders unknown API routes and wrong methods as problem details', function () {
    $this->getJson('/api/v1/nope')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['status' => 404, 'code' => 'not_found', 'title' => 'Не знайдено.']);

    $this->getJson('/api/v1/auth/token')
        ->assertStatus(405)
        ->assertJsonPath('code', 'method_not_allowed');
});

it('hides internal errors behind server_error without debug', function () {
    config(['app.debug' => false]);
    Route::middleware('api')->get('/api/_test/boom', fn () => throw new RuntimeException('SQL with +380671234567'));

    $response = $this->getJson('/api/_test/boom')
        ->assertStatus(500)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertExactJson(['type' => 'about:blank', 'title' => 'Внутрішня помилка сервера.', 'status' => 500, 'code' => 'server_error']);

    expect($response->getContent())->not->toContain('380671234567');
});

it('leaves non-API routes to the default handler', function () {
    $response = $this->get('/nope')->assertNotFound();

    expect($response->headers->get('Content-Type'))->not->toBe('application/problem+json');
});

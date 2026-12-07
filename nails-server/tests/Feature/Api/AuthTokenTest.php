<?php

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\LoginCodes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * POST /api/v1/auth/token і POST /api/v1/auth/logout (задача 1.1.8, арх. 7.3, 7.4, 7.10, 7.11).
 */

beforeEach(function () {
    $this->member = MasterApi::member(tenant: ['timezone' => 'Europe/Kyiv']);
    $this->code = app(LoginCodes::class)->issue($this->member['phone']);
});

function loginBody(string $phone, string $code, array $extra = []): array
{
    return array_merge([
        'phone' => $phone,
        'code' => $code,
        'device_id' => 'install-1',
        'device_name' => 'Google Pixel 8',
    ], $extra);
}

it('exchanges a login code for a staff token of the member tenant', function () {
    CarbonImmutable::setTestNow('2026-12-06 10:00:00');
    // Код видається вже за «тестовим» часом: інакше він був би прострочений відносно нього.
    $code = app(LoginCodes::class)->issue($this->member['phone']);

    $response = $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $code))
        ->assertCreated()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.tenant_id', $this->member['tenant'])
        // Строк дії — 90 днів, у зсуві часового поясу тенанта (арх. 7.1).
        ->assertJsonPath('data.expires_at', '2027-03-06T12:00:00+02:00');

    $token = $response->json('data.token');
    $row = Seed::db()->table('personal_access_tokens')->where('id', MasterApi::tokenId($token))->first();

    expect($row->tenant_id)->toBe($this->member['tenant'])
        ->and($row->tokenable_id)->toBe($this->member['user'])
        ->and($row->device_id)->toBe('install-1')
        ->and($row->name)->toBe('Google Pixel 8')
        ->and(json_decode($row->abilities, true))->toBe(['staff'])
        ->and(Seed::db()->table('users')->where('id', $this->member['user'])->value('last_login_at'))->not->toBeNull();

    CarbonImmutable::setTestNow();
    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.user.id', $this->member['user']);
});

it('accepts the usual ways of writing a Ukrainian mobile number', function (string $written) {
    $local = '0'.substr($this->member['phone'], 4);
    $phone = str_replace('{local}', $local, str_replace('{e164}', $this->member['phone'], $written));

    $this->postJson('/api/v1/auth/token', loginBody($phone, $this->code))->assertCreated();
})->with([
    'E.164' => '{e164}',
    'local' => '{local}',
]);

// Значення наборів — замикання: Pest викликає їх після beforeEach, прив'язавши до тесту.
it('answers a wrong code, an unknown phone and a disabled user identically', function (array $body) {
    $this->postJson('/api/v1/auth/token', $body)
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'login_code_invalid')
        ->assertJsonPath('status', 422)
        ->assertJsonStructure(['type', 'title', 'status', 'code', 'errors' => ['code']]);
})->with([
    'wrong code' => [fn () => loginBody($this->member['phone'], $this->code === '000000' ? '111111' : '000000')],
    'unknown phone' => [fn () => loginBody('+380501112233', $this->code)],
    'disabled user' => [function () {
        Seed::db()->table('users')->where('id', $this->member['user'])->update(['disabled_at' => now()]);

        return loginBody($this->member['phone'], $this->code);
    }],
]);

it('accepts a code only once', function () {
    $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $this->code))->assertCreated();
    $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $this->code))
        ->assertStatus(422)->assertJsonPath('code', 'login_code_invalid');
});

it('validates the request body with problem details and field errors', function (array $body, array $fields) {
    $this->postJson('/api/v1/auth/token', $body)
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors($fields);
})->with([
    'empty body' => [[], ['phone', 'code', 'device_id', 'device_name']],
    'not a Ukrainian mobile' => [['phone' => '+14155550100', 'code' => '123456', 'device_id' => 'd', 'device_name' => 'n'], ['phone']],
    'tenant is not a uuid' => [['phone' => '+380671234567', 'code' => '123456', 'device_id' => 'd', 'device_name' => 'n', 'tenant_id' => 'x'], ['tenant_id']],
]);

it('returns Ukrainian validation messages', function () {
    $this->postJson('/api/v1/auth/token', [])
        ->assertJsonPath('errors.device_id.0', "Поле ідентифікатор пристрою обов'язкове.")
        ->assertJsonPath('title', 'Перевірте введені дані.');
});

it('picks the requested tenant or else the oldest active membership', function () {
    // Друге, новіше членство того самого користувача в іншому тенанті.
    $second = Seed::tenant();
    $staff = Seed::staff($second, $this->member['user']);
    Seed::membership($second, $this->member['user'], $staff);
    Seed::db()->table('tenant_memberships')->where('id', $this->member['membership'])->update(['created_at' => now()->subMinute()]);
    Seed::db()->table('tenant_memberships')->where('tenant_id', $second)->update(['created_at' => now()]);

    $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $this->code))
        ->assertCreated()->assertJsonPath('data.tenant_id', $this->member['tenant']);

    $code = app(LoginCodes::class)->issue($this->member['phone']);

    $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $code, ['tenant_id' => strtoupper($second), 'device_id' => 'install-2']))
        ->assertCreated()->assertJsonPath('data.tenant_id', $second);
});

it('refuses a tenant without an active membership of the user', function () {
    $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $this->code, ['tenant_id' => Seed::tenant()]))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors(['tenant_id']);
});

it('tells a user with a valid code but no active membership that there is no access', function () {
    Seed::db()->table('tenant_memberships')->where('id', $this->member['membership'])->update(['status' => 'disabled']);

    $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $this->code))
        ->assertForbidden()
        ->assertJsonPath('code', 'no_active_membership');
});

it('replaces the previous token of the same device on a repeated login', function () {
    $old = $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $this->code))->json('data.token');
    $otherDevice = MasterApi::token($this->member['user'], $this->member['tenant'], deviceId: 'tablet');

    $code = app(LoginCodes::class)->issue($this->member['phone']);
    $new = $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $code))->json('data.token');

    $ids = Seed::db()->table('personal_access_tokens')->pluck('id')->all();

    expect($ids)->toHaveCount(2)
        ->toContain(MasterApi::tokenId($new), MasterApi::tokenId($otherDevice))
        ->not->toContain(MasterApi::tokenId($old));
});

it('limits login attempts per IP address', function () {
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/auth/token', loginBody('+380501112233', '000000'))->assertStatus(422);
    }

    $this->postJson('/api/v1/auth/token', loginBody($this->member['phone'], $this->code))
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('Retry-After')
        ->assertJsonPath('code', 'too_many_requests');
});

it('revokes the current token on logout, even when the membership is disabled', function () {
    $token = MasterApi::token($this->member['user'], $this->member['tenant']);
    $other = MasterApi::token($this->member['user'], $this->member['tenant'], deviceId: 'tablet');
    Seed::db()->table('tenant_memberships')->where('id', $this->member['membership'])->update(['status' => 'disabled']);

    $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();

    expect(Seed::db()->table('personal_access_tokens')->pluck('id')->all())->toBe([MasterApi::tokenId($other)]);

    $this->app['auth']->forgetGuards();
    $this->withToken($token)->postJson('/api/v1/auth/logout')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');
});

it('does not let a token without the staff ability into the master API', function () {
    $user = User::query()->findOrFail($this->member['user']);
    $token = $user->createTenantToken($this->member['tenant'], 'client', ['client'], new DateTimeImmutable('+1 day'))->plainTextToken;

    $this->withToken($token)->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('rejects an expired token with 401 problem details', function () {
    $token = MasterApi::token($this->member['user'], $this->member['tenant'], '-1 minute');

    $this->withToken($token)->getJson('/api/v1/me')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'unauthenticated');
});

it('answers 401 problem details even without Accept: application/json', function () {
    $this->get('/api/v1/me', ['Authorization' => 'Bearer '.Str::uuid()->toString().'|'.Str::random(40)])
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'unauthenticated');
});

<?php

use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Ковзний строк дії токена майстра й рідкісний запис last_used_at (задача 1.1.8, арх. 7.3; RenewStaffToken).
 */

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-06 10:00:00');
    $this->member = MasterApi::member();
});

afterEach(fn () => CarbonImmutable::setTestNow());

/**
 * @return object{last_used_at: ?string, expires_at: string}
 */
function tokenRow(string $plain): object
{
    return Seed::db()->table('personal_access_tokens')->where('id', MasterApi::tokenId($plain))->first();
}

function touchToken(string $plain, array $values): void
{
    Seed::db()->table('personal_access_tokens')->where('id', MasterApi::tokenId($plain))->update($values);
}

it('extends a staff token to 90 days once less than 60 days are left', function () {
    $token = MasterApi::token($this->member['user'], $this->member['tenant'], '+59 days');

    $this->withToken($token)->getJson('/api/v1/me')->assertOk();

    expect(CarbonImmutable::parse(tokenRow($token)->expires_at)->equalTo(CarbonImmutable::now()->addDays(90)))->toBeTrue();
});

it('keeps the expiry while more than 60 days are left', function () {
    $token = MasterApi::token($this->member['user'], $this->member['tenant'], '+61 days');
    $before = tokenRow($token)->expires_at;

    $this->withToken($token)->getJson('/api/v1/me')->assertOk();

    expect(tokenRow($token)->expires_at)->toBe($before);
});

it('writes last_used_at at most once per 15 minutes', function () {
    $token = MasterApi::token($this->member['user'], $this->member['tenant']);

    // Перший запит ставить last_used_at.
    $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    expect(CarbonImmutable::parse(tokenRow($token)->last_used_at)->equalTo(CarbonImmutable::now()))->toBeTrue();

    // 5 хв тому — не оновлюється.
    touchToken($token, ['last_used_at' => CarbonImmutable::now()->subMinutes(5)]);
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    expect(CarbonImmutable::parse(tokenRow($token)->last_used_at)->equalTo(CarbonImmutable::now()->subMinutes(5)))->toBeTrue();

    // 20 хв тому — оновлюється.
    touchToken($token, ['last_used_at' => CarbonImmutable::now()->subMinutes(20)]);
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/me')->assertOk();
    expect(CarbonImmutable::parse(tokenRow($token)->last_used_at)->equalTo(CarbonImmutable::now()))->toBeTrue();
});

it('does not extend tokens without the staff ability', function () {
    $user = User::query()->findOrFail($this->member['user']);
    $plain = $user->createTenantToken($this->member['tenant'], 'client', ['client'], CarbonImmutable::now()->addHours(12))->plainTextToken;
    $before = tokenRow($plain)->expires_at;

    // Токен без staff не проходить в API майстра, але автентифікація (і подія) відбувається.
    $this->withToken($plain)->getJson('/api/v1/me')->assertForbidden();

    expect(tokenRow($plain)->expires_at)->toBe($before);
});

it('still rejects a token past its expiry', function () {
    $token = MasterApi::token($this->member['user'], $this->member['tenant'], '+1 day');
    CarbonImmutable::setTestNow('2026-12-08 10:00:00');

    $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
});

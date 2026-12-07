<?php

use App\Modules\Identity\Support\LoginCodes;
use Carbon\CarbonImmutable;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Тестовий акаунт для локальної розробки (ТЗ, блок уточнень; арх. 14.7): демо-майстер +380501234567 входить постійним
 * кодом 000000 (deploy/env/dev.env). Код діє лише за APP_ENV=local — у production і staging його не ввімкнути
 * (App\Modules\Identity\Support\LocalLoginCode).
 */

const LOCAL_LOGIN_DEMO_PHONE = '+380501234567';

beforeEach(function () {
    config(['auth.login_codes.local' => ['phone' => LOCAL_LOGIN_DEMO_PHONE, 'code' => '000000']]);
});

function localLogin(string $phone, string $code, string $device = 'install-1'): array
{
    return ['phone' => $phone, 'code' => $code, 'device_id' => $device, 'device_name' => 'Pixel 8'];
}

/** Майстер із номером демо-власника в окремому тенанті. */
function demoPhoneMember(): array
{
    $tenant = Seed::tenant();
    $user = Seed::user(LOCAL_LOGIN_DEMO_PHONE);
    $staff = Seed::staff($tenant, $user);
    Seed::membership($tenant, $user, $staff, 'active', 'owner');

    return ['tenant' => $tenant, 'user' => $user];
}

it('lets the dev demo account sign in with the permanent code into a cabinet with upcoming appointments', function () {
    $this->app['env'] = 'local';
    // Понеділок 01.02.2027, 08:00 за Києвом: записи — сьогодні, у вівторок і в середу.
    $this->travelTo(CarbonImmutable::parse('2027-02-01 08:00', 'Europe/Kyiv'));

    // Як сервіс setup dev-стека (compose.dev.yaml).
    $this->artisan('demo:seed', ['--owner-phone' => LOCAL_LOGIN_DEMO_PHONE, '--appointments' => true])->assertSuccessful();

    // Постійний: той самий код і вдруге, з іншого пристрою, у звичному записі номера.
    $this->postJson('/api/v1/auth/token', localLogin(LOCAL_LOGIN_DEMO_PHONE, '000000'))->assertCreated();
    $token = $this->postJson('/api/v1/auth/token', localLogin('0501234567', '000000', 'install-2'))
        ->assertCreated()
        ->json('data.token');

    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/api/v1/appointments?from=2027-02-01&to=2027-02-07')
        ->assertOk()
        ->assertJsonCount(9, 'data');
});

it('cannot enable the permanent code outside the local environment', function (string $environment) {
    $this->app['env'] = $environment;
    demoPhoneMember();

    $this->postJson('/api/v1/auth/token', localLogin(LOCAL_LOGIN_DEMO_PHONE, '000000'))
        ->assertStatus(422)
        ->assertJsonPath('code', 'login_code_invalid');
})->with(['production', 'staging', 'testing']);

it('accepts the permanent code only for the configured phone', function () {
    $this->app['env'] = 'local';
    $other = MasterApi::member();

    $this->postJson('/api/v1/auth/token', localLogin($other['phone'], '000000'))
        ->assertStatus(422)
        ->assertJsonPath('code', 'login_code_invalid');
});

it('ignores a permanent code that is not six digits', function (?string $configured, string $sent) {
    $this->app['env'] = 'local';
    config(['auth.login_codes.local.code' => $configured]);
    demoPhoneMember();

    $this->postJson('/api/v1/auth/token', localLogin(LOCAL_LOGIN_DEMO_PHONE, $sent))
        ->assertStatus(422)
        ->assertJsonPath('code', 'login_code_invalid');
})->with([
    'not set' => [null, '000000'],
    'empty' => ['', '000000'],
    'four digits' => ['0000', '0000'],
]);

it('keeps one-time codes working for the demo phone in the local environment', function () {
    $this->app['env'] = 'local';
    demoPhoneMember();
    $code = app(LoginCodes::class)->issue(LOCAL_LOGIN_DEMO_PHONE);

    $this->postJson('/api/v1/auth/token', localLogin(LOCAL_LOGIN_DEMO_PHONE, $code === '111111' ? '222222' : '111111'))
        ->assertStatus(422);
    $this->postJson('/api/v1/auth/token', localLogin(LOCAL_LOGIN_DEMO_PHONE, $code))->assertCreated();
});

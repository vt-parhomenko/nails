<?php

use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * GET /api/v1/me (задача 1.1.8, арх. 7.4, 10.8).
 */

it('returns the user, the token tenant, the role and the own staff record of a solo master', function () {
    $member = MasterApi::member(tenant: ['slug' => 'olena-nails', 'name' => 'Олена Манікюр', 'show_in_catalog' => true]);

    $response = $this->withToken(MasterApi::token($member['user'], $member['tenant']))->getJson('/api/v1/me')
        ->assertOk()
        ->assertExactJson(['data' => [
            'user' => ['id' => $member['user'], 'name' => null, 'phone' => $member['phone']],
            'tenant' => [
                'id' => $member['tenant'],
                'name' => 'Олена Манікюр',
                'slug' => 'olena-nails',
                'mode' => 'solo',
                'timezone' => 'Europe/Kyiv',
                'currency' => 'UAH',
            ],
            'role' => 'owner',
            'staff_id' => $member['staff'],
            'staff' => [['id' => $member['staff'], 'display_name' => 'Олена']],
        ]]);

    // Заготовка каталогу майстрів не віддається API (арх. 4.2, 7.4).
    expect($response->getContent())->not->toContain('show_in_catalog');
});

it('lists all active staff for a studio owner and only the own record for a master', function () {
    $owner = MasterApi::member('owner', ['mode' => 'studio'], name: 'Власниця');
    $master = MasterApi::member('master', tenantId: $owner['tenant'], name: 'Ірина');
    Seed::staff($owner['tenant'], attributes: ['display_name' => 'Звільнена', 'is_active' => false]);

    $this->withToken(MasterApi::token($owner['user'], $owner['tenant']))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.role', 'owner')
        ->assertJsonPath('data.tenant.mode', 'studio')
        ->assertJsonCount(2, 'data.staff');

    $this->app['auth']->forgetGuards();

    $this->withToken(MasterApi::token($master['user'], $master['tenant']))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.role', 'master')
        ->assertJsonPath('data.staff_id', $master['staff'])
        ->assertJsonPath('data.staff', [['id' => $master['staff'], 'display_name' => 'Ірина']]);
});

it('describes the tenant of the token, not another tenant of the same user', function () {
    $a = MasterApi::member(tenant: ['name' => 'A']);
    $tenantB = Seed::tenant(['name' => 'B']);
    Seed::membership($tenantB, $a['user'], Seed::staff($tenantB, $a['user']));

    $this->withToken(MasterApi::token($a['user'], $tenantB))->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.tenant.id', $tenantB)
        ->assertJsonPath('data.tenant.name', 'B');
});

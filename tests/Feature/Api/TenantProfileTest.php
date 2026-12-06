<?php

use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * GET/PATCH /api/v1/tenant (задача 1.2.12, арх. 4.2, 7.4): профіль, валідація контактів, If-Match, права в студії,
 * ізоляція тенантів, подія TenantProfileChanged → purge сторінок тенанта.
 */

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);

    $this->owner = MasterApi::member('owner', [
        'slug' => 'olena-nails',
        'name' => 'Олена Манікюр',
        'legal_name' => 'ФОП Коваль О. І.',
        'city' => 'Київ',
        'contacts' => json_encode(['phone_public' => '+380671112233']),
    ]);
    $this->token = MasterApi::token($this->owner['user'], $this->owner['tenant']);
});

/**
 * @param  array<string, mixed>  $body
 */
function patchTenant(object $test, array $body, ?string $ifMatch = '1', ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    $headers = $ifMatch === null ? [] : ['If-Match' => $ifMatch];

    return $test->withToken($token ?? $test->token)->patchJson('/api/v1/tenant', $body, $headers);
}

/**
 * @return array<string, mixed>
 */
function tenantRow(string $tenantId): array
{
    $row = (array) Seed::db()->table('tenants')->where('id', $tenantId)->sole();
    $row['contacts'] = json_decode((string) $row['contacts'], true);

    return $row;
}

it('returns the profile without catalog and legal fields', function () {
    $response = $this->withToken($this->token)->getJson('/api/v1/tenant')
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $this->owner['tenant'],
            'slug' => 'olena-nails',
            'name' => 'Олена Манікюр',
            'mode' => 'solo',
            'timezone' => 'Europe/Kyiv',
            'currency' => 'UAH',
            'city' => 'Київ',
            'address' => null,
            'address_precision' => 'exact',
            'lat' => null,
            'lng' => null,
            'contacts' => ['phone_public' => '+380671112233', 'instagram_username' => null, 'viber_url' => null],
            'version' => 1,
        ]]);

    expect($response->getContent())->not->toContain('show_in_catalog')->not->toContain('legal_name');
});

it('lets the owner change the profile and bumps the version', function () {
    patchTenant($this, [
        'name' => '  Студія Олени ',
        'mode' => 'studio',
        'city' => 'Львів',
        'address' => 'вул. Городоцька, 1',
        'address_precision' => 'district',
        'lat' => 49.8397,
        'lng' => '24.0297',
        'contacts' => [
            'phone_public' => '(044) 234-56-78',
            'instagram_username' => 'https://www.instagram.com/Olena.Nails/?igsh=abc',
            'viber_url' => '067 123 45 67',
        ],
        'show_in_catalog' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Студія Олени')
        ->assertJsonPath('data.mode', 'studio')
        ->assertJsonPath('data.address_precision', 'district')
        ->assertJsonPath('data.lat', 49.8397)
        ->assertJsonPath('data.lng', 24.0297)
        ->assertJsonPath('data.contacts', [
            'phone_public' => '+380442345678',
            'instagram_username' => 'olena.nails',
            'viber_url' => 'viber://chat?number=%2B380671234567',
        ])
        ->assertJsonPath('data.version', 2);

    expect(tenantRow($this->owner['tenant']))->toMatchArray([
        'name' => 'Студія Олени',
        'city' => 'Львів',
        'address' => 'вул. Городоцька, 1',
        'lat' => '49.839700',
        'lng' => '24.029700',
        'version' => 2,
        // Заготовка каталогу через API не змінюється (арх. 4.2).
        'show_in_catalog' => false,
    ]);

    $log = Seed::db()->table('action_log')->where('tenant_id', $this->owner['tenant'])->sole();
    expect($log)->toMatchObject([
        'actor_type' => 'staff',
        'actor_id' => $this->owner['staff'],
        'user_id' => $this->owner['user'],
        'entity_type' => 'tenant',
        'entity_id' => $this->owner['tenant'],
        'operation' => 'tenant.profile_update',
        'version_after' => 2,
    ])->and(json_decode((string) $log->before, true))->toMatchArray(['city' => 'Київ', 'mode' => 'solo'])
        ->and(json_decode((string) $log->after, true))->toMatchArray(['city' => 'Львів', 'mode' => 'studio']);

    Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => $job->urls === [
        'https://example.ua/olena-nails',
        'https://example.ua/olena-nails/book',
        'https://example.ua/olena-nails/tg',
        'https://example.ua/olena-nails/privacy',
    ]);
});

it('changes only the given fields and merges contacts by key', function () {
    patchTenant($this, ['contacts' => ['instagram_username' => '@olena.nails']])
        ->assertOk()
        ->assertJsonPath('data.city', 'Київ')
        ->assertJsonPath('data.contacts', ['phone_public' => '+380671112233', 'instagram_username' => 'olena.nails', 'viber_url' => null]);

    patchTenant($this, ['city' => '', 'contacts' => ['phone_public' => null]], '2')
        ->assertOk()
        ->assertJsonPath('data.city', null)
        ->assertJsonPath('data.contacts', ['phone_public' => null, 'instagram_username' => 'olena.nails', 'viber_url' => null])
        ->assertJsonPath('data.version', 3);

    expect(tenantRow($this->owner['tenant'])['contacts'])->toBe(['instagram_username' => 'olena.nails']);

    patchTenant($this, ['contacts' => ['instagram_username' => null]], '3')->assertOk();

    // Порожні контакти — об'єкт {}, а не масив (CHECK tenants_contacts_object).
    expect(Seed::db()->table('tenants')->where('id', $this->owner['tenant'])->value('contacts'))->toBe('{}');
});

it('writes nothing when nothing changes', function () {
    patchTenant($this, ['name' => 'Олена Манікюр', 'city' => 'Київ', 'contacts' => ['phone_public' => '067 111 22 33']])
        ->assertOk()
        ->assertJsonPath('data.version', 1);

    patchTenant($this, [])->assertOk()->assertJsonPath('data.version', 1);

    expect(Seed::db()->table('action_log')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('requires If-Match and refuses a stale version without changing anything', function () {
    patchTenant($this, ['city' => 'Одеса'], ifMatch: null)
        ->assertStatus(428)
        ->assertJsonPath('code', 'precondition_required');

    patchTenant($this, ['city' => 'Одеса'], ifMatch: '7')
        ->assertStatus(412)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'version_mismatch');

    patchTenant($this, ['city' => 'Одеса'], ifMatch: '"1"')->assertOk()->assertJsonPath('data.version', 2);

    // Друга зміна з тією самою (вже застарілою) версією — 412: чужі зміни не перезаписуються.
    patchTenant($this, ['city' => 'Харків'], ifMatch: '1')->assertStatus(412);

    expect(tenantRow($this->owner['tenant']))->toMatchArray(['city' => 'Одеса', 'version' => 2]);
    Queue::assertPushed(PurgeEdgeCache::class, 1);
});

it('lets a studio master read the profile and the share links but not change them', function () {
    Seed::db()->table('tenants')->where('id', $this->owner['tenant'])->update(['mode' => 'studio']);
    $master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Ірина');
    $token = MasterApi::token($master['user'], $master['tenant']);

    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/tenant')->assertOk()->assertJsonPath('data.name', 'Олена Манікюр');
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/tenant/share')->assertOk();

    patchTenant($this, ['city' => 'Одеса'], token: $token)
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');

    expect(tenantRow($this->owner['tenant'])['city'])->toBe('Київ');
    Queue::assertNothingPushed();
});

it('reads and changes only the tenant of the token', function () {
    $other = MasterApi::member('owner', ['name' => 'Інша студія', 'city' => 'Дніпро']);

    // Той самий користувач — власник і в другому тенанті: тенант визначає токен, а не користувач.
    $staffB = Seed::staff($other['tenant'], $this->owner['user']);
    Seed::membership($other['tenant'], $this->owner['user'], $staffB);
    $tokenB = MasterApi::token($this->owner['user'], $other['tenant'], deviceId: 'device-b');

    app('auth')->forgetGuards();
    $this->withToken($tokenB)->getJson('/api/v1/tenant')->assertOk()->assertJsonPath('data.id', $other['tenant']);

    patchTenant($this, ['city' => 'Одеса'])->assertOk()->assertJsonPath('data.id', $this->owner['tenant']);

    expect(tenantRow($other['tenant'])['city'])->toBe('Дніпро')
        ->and(tenantRow($this->owner['tenant'])['city'])->toBe('Одеса');

    patchTenant($this, ['city' => 'Полтава'], token: $tokenB)->assertOk()->assertJsonPath('data.id', $other['tenant']);

    expect(tenantRow($this->owner['tenant'])['city'])->toBe('Одеса');
});

it('accepts Instagram and Viber in the supported forms', function (array $contacts, array $stored) {
    patchTenant($this, ['contacts' => $contacts])->assertOk();

    expect(tenantRow($this->owner['tenant'])['contacts'])->toMatchArray($stored);
})->with([
    'Instagram name' => [['instagram_username' => 'olena_nails.kyiv'], ['instagram_username' => 'olena_nails.kyiv']],
    'Instagram link' => [['instagram_username' => 'instagram.com/olena.nails'], ['instagram_username' => 'olena.nails']],
    'Viber deep link' => [['viber_url' => 'viber://chat?number=%2B380501234567'], ['viber_url' => 'viber://chat?number=%2B380501234567']],
    'Viber https link' => [['viber_url' => 'https://invite.viber.com/?g2=AQB'], ['viber_url' => 'https://invite.viber.com/?g2=AQB']],
    'Viber by phone' => [['viber_url' => '+380 50 123 45 67'], ['viber_url' => 'viber://chat?number=%2B380501234567']],
    'mobile public phone' => [['phone_public' => '0501234567'], ['phone_public' => '+380501234567']],
]);

it('rejects invalid profile values with field errors', function (array $body, string $field) {
    patchTenant($this, $body)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => [$field]]);

    expect(tenantRow($this->owner['tenant'])['version'])->toBe(1);
})->with([
    'Instagram with spaces' => [['contacts' => ['instagram_username' => 'olena nails']], 'contacts.instagram_username'],
    'Instagram too long' => [['contacts' => ['instagram_username' => str_repeat('a', 31)]], 'contacts.instagram_username'],
    'Instagram post link' => [['contacts' => ['instagram_username' => 'https://instagram.com/p/Cx1/']], 'contacts.instagram_username'],
    'Viber plain http' => [['contacts' => ['viber_url' => 'http://vb.me/olena']], 'contacts.viber_url'],
    'Viber javascript' => [['contacts' => ['viber_url' => 'javascript:alert(1)']], 'contacts.viber_url'],
    'Viber too long' => [['contacts' => ['viber_url' => 'https://vb.me/'.str_repeat('a', 250)]], 'contacts.viber_url'],
    'Viber landline' => [['contacts' => ['viber_url' => '044 234 56 78']], 'contacts.viber_url'],
    'foreign public phone' => [['contacts' => ['phone_public' => '+48601234567']], 'contacts.phone_public'],
    'unknown contact' => [['contacts' => ['telegram' => 'olena']], 'contacts'],
    'contacts not an object' => [['contacts' => 'olena'], 'contacts'],
    'empty name' => [['name' => '  '], 'name'],
    'name with a line break' => [['name' => "Олена\nМанікюр"], 'name'],
    'name too long' => [['name' => str_repeat('я', 101)], 'name'],
    'city too long' => [['city' => str_repeat('я', 101)], 'city'],
    'address too long' => [['address' => str_repeat('я', 201)], 'address'],
    'unknown mode' => [['mode' => 'salon'], 'mode'],
    'unknown precision' => [['address_precision' => 'street'], 'address_precision'],
    'latitude alone' => [['lat' => 50.45], 'lng'],
    'longitude cleared alone' => [['lat' => 50.45, 'lng' => null], 'lng'],
    'latitude out of range' => [['lat' => 91, 'lng' => 30], 'lat'],
    'longitude not a number' => [['lat' => 50, 'lng' => '30,5'], 'lng'],
]);

it('clears coordinates only as a pair', function () {
    patchTenant($this, ['lat' => 50.4501, 'lng' => 30.5234])->assertOk();
    patchTenant($this, ['lat' => null, 'lng' => null], '2')->assertOk()->assertJsonPath('data.lat', null)->assertJsonPath('data.lng', null);
});

it('refuses the solo mode while a studio has several active masters', function () {
    Seed::db()->table('tenants')->where('id', $this->owner['tenant'])->update(['mode' => 'studio']);
    $second = Seed::staff($this->owner['tenant'], attributes: ['display_name' => 'Ірина']);

    patchTenant($this, ['mode' => 'solo'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.mode.0', __('tenants.solo_with_several_staff'));

    Seed::db()->table('staff')->where('id', $second)->update(['is_active' => false]);

    patchTenant($this, ['mode' => 'solo'])->assertOk()->assertJsonPath('data.mode', 'solo');
});

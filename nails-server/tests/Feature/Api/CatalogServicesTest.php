<?php

use App\Platform\EdgeCache\PurgeEdgeCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Стандартний довідник у API майстра (задача 1.2.1, арх. 4.3, 4.3.1, 7.4): GET /catalog/services і послуга
 * «з довідника» проти кастомної — створюються, редагуються й показуються однаково; деактивована позиція довідника
 * не пропонується, а наявні послуги з нею працюють далі.
 */

/**
 * Довідник: дві активні категорії (у другій — позиція main і addon), неактивна категорія з активною позицією
 * та неактивна позиція в активній категорії.
 *
 * @return array<string, string> ключ => id
 */
function catalogApiFixture(): array
{
    $db = Seed::db();
    $ids = [];
    $suffix = Str::lower(Str::random(5));

    foreach ([
        ['manicure', 'Манікюр', 1, true],
        ['coating', 'Покриття', 2, true],
        ['retired_cat', 'Прибрана категорія', 3, false],
        ['empty', 'Порожня категорія', 4, true],
    ] as [$key, $name, $position, $active]) {
        $ids[$key] = (string) Str::uuid7();
        $db->table('catalog_categories')->insert([
            'id' => $ids[$key], 'code' => "{$key}_{$suffix}", 'name_uk' => $name, 'position' => $position, 'is_active' => $active,
        ]);
    }

    foreach ([
        ['hardware', 'manicure', 'Манікюр апаратний', 'main', ['апаратний', 'аппаратный'], 2, true],
        ['classic', 'manicure', 'Манікюр класичний', 'main', ['манік'], 1, true],
        ['retired', 'manicure', 'Прибрана позиція', 'main', ['стара'], 3, false],
        ['gel', 'coating', 'Покриття гель-лаком', 'addon', ['гелька'], 1, true],
        ['orphan', 'retired_cat', 'Позиція прибраної категорії', 'main', ['сирота'], 1, true],
    ] as [$key, $category, $name, $kind, $synonyms, $position, $active]) {
        $ids[$key] = (string) Str::uuid7();
        $db->table('catalog_services')->insert([
            'id' => $ids[$key], 'category_id' => $ids[$category], 'code' => "{$key}_{$suffix}", 'name_uk' => $name,
            'default_kind' => $kind, 'synonyms' => '{'.implode(',', $synonyms).'}', 'position' => $position, 'is_active' => $active,
        ]);
    }

    $ids['suffix'] = $suffix;

    return $ids;
}

/**
 * @param  array<string, mixed>  $body
 */
function postCatalogService(object $test, array $body): TestResponse
{
    return $test->withToken($test->token)->postJson('/api/v1/services', $body);
}

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);
    $this->catalog = catalogApiFixture();
    $this->owner = MasterApi::member('owner');
    $this->token = MasterApi::token($this->owner['user'], $this->owner['tenant']);
});

it('lists active categories with active services, in order, with the kind hint and synonyms', function () {
    $c = $this->catalog;

    $this->withToken($this->token)->getJson('/api/v1/catalog/services')
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => $c['manicure'], 'code' => "manicure_{$c['suffix']}", 'name' => 'Манікюр', 'services' => [
                ['id' => $c['classic'], 'code' => "classic_{$c['suffix']}", 'name' => 'Манікюр класичний', 'default_kind' => 'main', 'synonyms' => ['манік']],
                ['id' => $c['hardware'], 'code' => "hardware_{$c['suffix']}", 'name' => 'Манікюр апаратний', 'default_kind' => 'main', 'synonyms' => ['апаратний', 'аппаратный']],
            ]],
            ['id' => $c['coating'], 'code' => "coating_{$c['suffix']}", 'name' => 'Покриття', 'services' => [
                ['id' => $c['gel'], 'code' => "gel_{$c['suffix']}", 'name' => 'Покриття гель-лаком', 'default_kind' => 'addon', 'synonyms' => ['гелька']],
            ]],
        ]]);
});

it('is available to any member and only with a staff token', function () {
    $master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Ірина');

    $this->withToken(MasterApi::token($master['user'], $master['tenant']))->getJson('/api/v1/catalog/services')->assertOk();

    app('auth')->forgetGuards();
    $this->withToken('nope')->getJson('/api/v1/catalog/services')->assertUnauthorized();
});

it('creates a catalog service with the category and kind from the catalog and a custom one with the same shape', function () {
    $fromCatalog = postCatalogService($this, [
        'catalog_service_id' => $this->catalog['gel'],
        'name' => 'Гель-лак',
        'duration_min' => 30,
        'price_amount' => 25000,
    ])->assertCreated()
        ->assertJsonPath('data.kind', 'addon')
        ->assertJsonPath('data.catalog_service_id', $this->catalog['gel'])
        ->assertJsonPath('data.catalog_category_id', $this->catalog['coating']);

    $custom = postCatalogService($this, [
        'catalog_category_id' => $this->catalog['manicure'],
        'name' => 'Експрес-манікюр',
        'duration_min' => 45,
        'price_amount' => 30000,
    ])->assertCreated()
        ->assertJsonPath('data.kind', 'main')
        ->assertJsonPath('data.catalog_service_id', null)
        ->assertJsonPath('data.catalog_category_id', $this->catalog['manicure']);

    $other = postCatalogService($this, ['name' => 'Чай для клієнтки', 'kind' => 'addon', 'duration_min' => 0, 'price_amount' => 0])
        ->assertCreated()
        ->assertJsonPath('data.catalog_category_id', null);

    // Однакова форма для послуги з довідника й своєї (арх. 4.3).
    expect(array_keys($fromCatalog->json('data')))->toBe(array_keys($custom->json('data')))
        ->and(array_keys($other->json('data')))->toBe(array_keys($custom->json('data')))
        ->and(Seed::db()->table('services')->where('tenant_id', $this->owner['tenant'])->orderBy('position')->get(['catalog_service_id', 'catalog_category_id', 'position'])
            ->map(fn (object $s) => [$s->catalog_service_id, $s->catalog_category_id, $s->position])->all())
        ->toBe([
            [$this->catalog['gel'], $this->catalog['coating'], 1],
            [null, $this->catalog['manicure'], 2],
            [null, null, 3],
        ]);
});

it('rejects unavailable catalog positions and categories', function (string $field, Closure $body) {
    postCatalogService($this, [...$body($this->catalog), 'name' => 'Послуга', 'duration_min' => 60, 'price_amount' => 1000])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors([$field]);

    expect(Seed::db()->table('services')->count())->toBe(0);
})->with([
    'retired position' => ['catalog_service_id', fn (array $c) => ['catalog_service_id' => $c['retired']]],
    'position of a retired category' => ['catalog_service_id', fn (array $c) => ['catalog_service_id' => $c['orphan']]],
    'unknown position' => ['catalog_service_id', fn () => ['catalog_service_id' => (string) Str::uuid7()]],
    'not a uuid' => ['catalog_service_id', fn () => ['catalog_service_id' => 'manicure_classic']],
    'retired category' => ['catalog_category_id', fn (array $c) => ['catalog_category_id' => $c['retired_cat']]],
    'another category for a catalog position' => ['catalog_category_id', fn (array $c) => ['catalog_service_id' => $c['classic'], 'catalog_category_id' => $c['coating']]],
]);

it('accepts the category of the catalog position when the form sends it back', function () {
    postCatalogService($this, [
        'catalog_service_id' => $this->catalog['classic'],
        'catalog_category_id' => $this->catalog['manicure'],
        'name' => 'Манікюр',
        'duration_min' => 60,
        'price_amount' => 40000,
    ])->assertCreated()->assertJsonPath('data.catalog_category_id', $this->catalog['manicure']);
});

it('edits catalog and custom services the same way and moves a service between them', function () {
    $catalogService = postCatalogService($this, ['catalog_service_id' => $this->catalog['classic'], 'name' => 'Манікюр', 'duration_min' => 60, 'price_amount' => 40000])->json('data.id');
    $customService = postCatalogService($this, ['name' => 'Свій манікюр', 'duration_min' => 60, 'price_amount' => 40000])->json('data.id');

    foreach ([$catalogService, $customService] as $id) {
        app('auth')->forgetGuards();
        $this->withToken($this->token)->patchJson("/api/v1/services/{$id}", ['name' => 'Новий манікюр', 'price_amount' => 45000], ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Новий манікюр')
            ->assertJsonPath('data.price_amount', 45000)
            ->assertJsonPath('data.version', 2);
    }

    // Своя → з довідника: категорію ставить довідник.
    app('auth')->forgetGuards();
    $this->withToken($this->token)->patchJson("/api/v1/services/{$customService}", ['catalog_service_id' => $this->catalog['hardware']], ['If-Match' => '2'])
        ->assertOk()
        ->assertJsonPath('data.catalog_service_id', $this->catalog['hardware'])
        ->assertJsonPath('data.catalog_category_id', $this->catalog['manicure']);

    // Категорію послуги з довідника не змінити окремо.
    app('auth')->forgetGuards();
    $this->withToken($this->token)->patchJson("/api/v1/services/{$customService}", ['catalog_category_id' => $this->catalog['coating']], ['If-Match' => '3'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['catalog_category_id']);

    // З довідника → своя: категорія лишається, її можна змінити.
    app('auth')->forgetGuards();
    $this->withToken($this->token)->patchJson("/api/v1/services/{$catalogService}", ['catalog_service_id' => null, 'catalog_category_id' => $this->catalog['coating']], ['If-Match' => '2'])
        ->assertOk()
        ->assertJsonPath('data.catalog_service_id', null)
        ->assertJsonPath('data.catalog_category_id', $this->catalog['coating']);
});

describe('a catalog position retired after services were made from it', function () {
    beforeEach(function () {
        CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
        $this->fixture = PublicApi::tenant();
        $user = Seed::user();
        $staff = Seed::staff($this->fixture['tenant'], $user, ['display_name' => 'Власниця', 'is_bookable' => false]);
        Seed::membership($this->fixture['tenant'], $user, $staff);
        $this->token = MasterApi::token($user, $this->fixture['tenant']);

        $this->service = postCatalogService($this, [
            'catalog_service_id' => $this->catalog['hardware'],
            'name' => 'Апаратний манікюр',
            'duration_min' => 60,
            'price_amount' => 45000,
        ])->assertCreated()->json('data.id');

        // Так позицію прибирає catalog:seed: рядок лишається, is_active = false (арх. 4.3.1).
        Seed::db()->table('catalog_services')->where('id', $this->catalog['hardware'])->update(['is_active' => false]);
        app('auth')->forgetGuards();
    });

    it('is no longer offered but cannot be picked for a new service', function () {
        $this->withToken($this->token)->getJson('/api/v1/catalog/services')
            ->assertOk()
            ->assertJsonMissing(['id' => $this->catalog['hardware']]);

        app('auth')->forgetGuards();
        postCatalogService($this, ['catalog_service_id' => $this->catalog['hardware'], 'name' => 'Ще один', 'duration_min' => 60, 'price_amount' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['catalog_service_id']);
    });

    it('keeps existing services working: listed, editable with the same position, bookable', function () {
        $this->withToken($this->token)->getJson("/api/v1/services/{$this->service}")
            ->assertOk()
            ->assertJsonPath('data.catalog_service_id', $this->catalog['hardware']);

        // Застосунок надсилає форму цілком, разом із тією самою (уже прибраною) позицією.
        app('auth')->forgetGuards();
        $this->withToken($this->token)->patchJson("/api/v1/services/{$this->service}", [
            'catalog_service_id' => $this->catalog['hardware'],
            'catalog_category_id' => $this->catalog['manicure'],
            'name' => 'Апаратний манікюр люкс',
            'duration_min' => 75,
        ], ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.catalog_service_id', $this->catalog['hardware'])
            ->assertJsonPath('data.duration_min', 75);

        // А іншу прибрану позицію обрати не можна.
        app('auth')->forgetGuards();
        $this->withToken($this->token)->patchJson("/api/v1/services/{$this->service}", ['catalog_service_id' => $this->catalog['retired']], ['If-Match' => '2'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['catalog_service_id']);

        $this->getJson("/api/public/v1/{$this->fixture['slug']}/availability/slots?".http_build_query([
            'service' => $this->service, 'staff' => $this->fixture['staff'], 'date' => PublicApi::TUESDAY,
        ]))
            ->assertOk()
            ->assertJsonPath('data.duration_min', 75)
            ->assertJsonPath('data.slots.0.start', '2026-12-08T09:00:00+02:00');
    });
});

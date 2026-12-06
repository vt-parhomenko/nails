<?php

use App\Modules\Ops\Console\Commands\CatalogSeedCommand;
use App\Platform\Support\Casts\PostgresTextArray;
use Tests\Support\Schema\Seed;

/*
 * catalog:seed (задача 1.1.4, арх. 4.3.1): повний стартовий довідник під nails_ops; повтор нічого не дублює,
 * прибрана позиція деактивується, змінена — оновлюється.
 */

/**
 * @return array{categories: list<array{code: string, name: string}>, services: list<array{code: string, category: string, name: string, kind: string, synonyms: list<string>}>}
 */
function catalogData(): array
{
    return require base_path(CatalogSeedCommand::DATA_FILE);
}

it('seeds the full starting catalog from the data file', function () {
    $this->artisan('catalog:seed')
        ->expectsOutputToContain('Категорії: +10')
        ->expectsOutputToContain('Послуги: +63')
        ->assertSuccessful();

    $db = Seed::db();
    $data = catalogData();
    $service = $db->table('catalog_services')->where('code', 'manicure_with_gel_polish')->first();
    $category = $db->table('catalog_categories')->where('id', $service->category_id)->first();
    $expected = collect($data['services'])->firstWhere('code', 'manicure_with_gel_polish');

    expect($db->table('catalog_categories')->pluck('code')->sort()->values()->all())
        ->toBe(collect($data['categories'])->pluck('code')->sort()->values()->all())
        ->and($db->table('catalog_services')->count())->toBe(count($data['services']))
        ->and($db->table('catalog_services')->where('is_active', false)->count())->toBe(0)
        ->and([$category->code, $category->position])->toBe(['manicure', 1])
        ->and([$service->name_uk, $service->default_kind, $service->position])->toBe(['Манікюр із покриттям гель-лаком', 'main', 5])
        ->and(PostgresTextArray::parse($service->synonyms))->toBe($expected['synonyms'])
        ->and($db->table('catalog_categories')->where('code', 'depilation')->value('position'))->toBe(10);
});

it('changes nothing when run again', function () {
    $this->artisan('catalog:seed')->assertSuccessful();
    $before = Seed::db()->table('catalog_services')->orderBy('code')->get(['id', 'code', 'updated_at'])->all();

    $this->artisan('catalog:seed')
        ->expectsOutputToContain('Довідник уже актуальний')
        ->assertSuccessful();

    expect(Seed::db()->table('catalog_services')->orderBy('code')->get(['id', 'code', 'updated_at'])->all())->toEqual($before)
        ->and(Seed::db()->table('catalog_categories')->count())->toBe(10);
});

it('deactivates positions missing from the data, keeps services that use them, and updates changed ones', function () {
    $this->artisan('catalog:seed')->assertSuccessful();

    $db = Seed::db();
    $categoryId = $db->table('catalog_categories')->where('code', 'manicure')->value('id');
    $legacyId = $db->table('catalog_services')->insertGetId([
        'category_id' => $categoryId, 'code' => 'manicure_legacy', 'name_uk' => 'Стара позиція', 'default_kind' => 'main',
    ]);
    $legacyCategoryId = $db->table('catalog_categories')->insertGetId(['code' => 'legacy', 'name_uk' => 'Стара категорія']);
    $db->table('catalog_services')->where('code', 'manicure_classic')->update(['name_uk' => 'Застаріла назва', 'is_active' => false]);

    $tenant = Seed::tenant();
    $db->table('services')->insert([
        'tenant_id' => $tenant, 'catalog_service_id' => $legacyId, 'catalog_category_id' => $categoryId,
        'name' => 'Мій манікюр', 'duration_min' => 60,
    ]);

    $this->artisan('catalog:seed')
        ->expectsOutputToContain('Категорії: +0, змінено 0, деактивовано 1. Послуги: +0, змінено 1, деактивовано 1.')
        ->assertSuccessful();

    expect($db->table('catalog_services')->where('id', $legacyId)->value('is_active'))->toBeFalse()
        ->and($db->table('catalog_categories')->where('id', $legacyCategoryId)->value('is_active'))->toBeFalse()
        ->and($db->table('catalog_services')->where('code', 'manicure_classic')->first(['name_uk', 'is_active']))
        ->toEqual((object) ['name_uk' => 'Манікюр класичний (обрізний)', 'is_active' => true])
        ->and($db->table('services')->where('catalog_service_id', $legacyId)->count())->toBe(1);
});

it('logs the call', function () {
    $this->artisan('catalog:seed')->assertSuccessful();

    $entry = Seed::db()->table('ops_audit_log')->first();

    expect([$entry->command, $entry->args, $entry->exit_code, $entry->operator])->toBe(['catalog:seed', '{}', 0, 'test-operator']);
});

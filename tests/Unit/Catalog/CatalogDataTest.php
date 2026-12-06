<?php

use App\Modules\Ops\Console\Commands\CatalogSeedCommand;

/*
 * Дані сідера довідника (арх. 4.3.1, задача 1.1.4): унікальні коди, активна категорія в кожної послуги,
 * нормалізовані синоніми. Тест не потребує БД.
 */

/**
 * @return array{categories: list<array<string, mixed>>, services: list<array<string, mixed>>, retired: list<string>}
 */
function catalogSeedData(): array
{
    return require dirname(__DIR__, 3).'/'.CatalogSeedCommand::DATA_FILE;
}

it('has unique, well-formed codes that are never reused', function () {
    $data = catalogSeedData();
    $categoryCodes = array_column($data['categories'], 'code');
    $serviceCodes = array_column($data['services'], 'code');
    $all = array_merge($categoryCodes, $serviceCodes);

    expect($categoryCodes)->toHaveCount(count(array_unique($categoryCodes)))
        ->and($serviceCodes)->toHaveCount(count(array_unique($serviceCodes)))
        ->and(array_intersect($categoryCodes, $serviceCodes))->toBe([])
        ->and(array_intersect($all, $data['retired']))->toBe([]);

    foreach ($all as $code) {
        expect($code)->toMatch('/^[a-z][a-z0-9_]{1,63}$/');
    }
});

it('has the 10 starting categories in display order', function () {
    expect(array_column(catalogSeedData()['categories'], 'code'))->toBe([
        'manicure', 'hand_coating', 'nail_extension', 'nail_design', 'pedicure',
        'podology', 'hand_foot_care', 'brows', 'lashes', 'depilation',
    ]);
});

it('gives every service an active category, a name and a main or addon kind', function () {
    $data = catalogSeedData();
    $categories = array_column($data['categories'], 'code');

    expect($data['services'])->toHaveCount(63);

    foreach ($data['services'] as $service) {
        expect($service['category'])->toBeIn($categories)
            ->and($service['kind'])->toBeIn(['main', 'addon'])
            ->and(trim($service['name']))->not->toBe('')
            ->and($service['name'])->not->toContain('’')->not->toContain('ʼ');
    }

    foreach ($data['categories'] as $category) {
        expect(trim($category['name']))->not->toBe('');
    }
});

it('keeps services of one category together so that positions follow the file', function () {
    $seen = [];
    $previous = null;

    foreach (catalogSeedData()['services'] as $service) {
        if ($service['category'] !== $previous) {
            expect($seen)->not->toContain($service['category']);
            $seen[] = $previous = $service['category'];
        }
    }

    expect($seen)->toBe(array_column(catalogSeedData()['categories'], 'code'));
});

it('has normalized synonyms: lower case, trimmed, single spaces, ASCII apostrophe, no duplicates', function () {
    foreach (catalogSeedData()['services'] as $service) {
        $synonyms = $service['synonyms'];

        expect($synonyms)->not->toBeEmpty()
            ->and($synonyms)->toBe(array_values(array_unique($synonyms)));

        foreach ($synonyms as $synonym) {
            expect($synonym)->toBeString()
                ->and($synonym)->toBe(mb_strtolower($synonym))
                ->and($synonym)->toBe(trim($synonym))
                ->and($synonym)->not->toBe('')
                ->and($synonym)->not->toMatch('/\s{2,}|[’ʼ`]/u');
        }
    }
});

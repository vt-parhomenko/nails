<?php

use App\Modules\Catalog\Support\AliasNormalizer;
use Illuminate\Validation\ValidationException;

/*
 * Розмовні назви послуг (задача 1.2.1, арх. 4.3): ті самі правила нормалізації, що й у синонімів довідника
 * (CatalogDataTest): нижній регістр, без пробілів на краях, по одному всередині, апостроф ASCII.
 */

it('normalizes case, spaces and apostrophes', function (string $input, string $expected) {
    expect(AliasNormalizer::normalize($input))->toBe($expected);
})->with([
    ['Манік', 'манік'],
    ['  гель   лак ', 'гель лак'],
    ["Гель-\tЛак", 'гель- лак'],
    ['пʼятка', "п'ятка"],
    ['п’ятка', "п'ятка"],
    ['п`ятка', "п'ятка"],
    ['ШЕЛАК', 'шелак'],
]);

it('drops empty and repeated names keeping the first occurrence order', function () {
    expect(AliasNormalizer::normalizeAll(['Нігті', ' ', 'нігті', 'Гелька', 'НІГТІ ']))->toBe(['нігті', 'гелька']);
});

it('returns validated names sorted by bytes and rejects too long ones', function () {
    expect(AliasNormalizer::validated(['нігті', 'гелька', 'манік']))->toBe(['гелька', 'манік', 'нігті']);

    AliasNormalizer::validated([str_repeat('я', AliasNormalizer::MAX_LENGTH + 1)]);
})->throws(ValidationException::class);

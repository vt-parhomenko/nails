<?php

use App\Platform\Support\Casts\PostgresTextArray;

/*
 * Каст text[] PostgreSQL (catalog_services.synonyms). Справжній обмін із БД — SliceSchemaTest.
 */

it('parses array literals as PostgreSQL prints them', function (string $literal, array $expected) {
    expect(PostgresTextArray::parse($literal))->toBe($expected);
})->with([
    'empty' => ['{}', []],
    'plain' => ['{манік,маникюр}', ['манік', 'маникюр']],
    'quoted with spaces' => ['{"гель лак",нігті}', ['гель лак', 'нігті']],
    'escaped quote and backslash' => ['{"a\"b","c\\\\d"}', ['a"b', 'c\d']],
    'comma and braces inside quotes' => ['{"x, y","{z}"}', ['x, y', '{z}']],
    'empty string element' => ['{""}', ['']],
    'quoted NULL is a string' => ['{"NULL"}', ['NULL']],
]);

it('rejects NULL elements and malformed literals', function (string $literal) {
    expect(fn () => PostgresTextArray::parse($literal))->toThrow(UnexpectedValueException::class);
})->with([
    'NULL element' => ['{a,NULL}'],
    'nested array' => ['{{a,b}}'],
    'no braces' => ['a,b'],
    'trailing comma' => ['{a,}'],
    'unterminated quote' => ['{"a}'],
]);

it('formats a list that parses back unchanged', function () {
    $items = ['нігті', 'гель-лак', 'з комою, і "лапками"', 'зі \\ слешем', '', 'NULL', '{x}'];

    expect(PostgresTextArray::parse(PostgresTextArray::format($items)))->toBe($items)
        ->and(PostgresTextArray::format([]))->toBe('{}');
});

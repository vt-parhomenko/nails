<?php

use App\Modules\Tenants\Enums\AccentPreset;
use App\Modules\Tenants\Support\AccentColor;
use App\Platform\Media\ImageProcessor;

/*
 * Колір акценту лендінгу (задача 1.3.1, арх. 11.7): пресети, нормалізація HEX, контраст за WCAG 2.2 — текст на акценті
 * завжди ≥ 4,5:1, власний колір — ≥ 3:1 з білим тлом; ширини варіантів фото.
 */

it('has 8 presets readable as text on the white page, violet by default', function () {
    expect(AccentPreset::cases())->toHaveCount(8)
        ->and(AccentPreset::DEFAULT->color())->toBe('#7b5bd6');

    foreach (AccentPreset::cases() as $preset) {
        expect(AccentColor::contrast($preset->color(), '#ffffff'))->toBeGreaterThanOrEqual(4.5, $preset->value);
    }
});

it('normalizes presets and HEX colours', function (string $input, ?string $expected) {
    expect(AccentColor::normalize($input))->toBe($expected);
})->with([
    ['violet', 'violet'],
    [' Teal ', 'teal'],
    ['#A0306B', '#a0306b'],
    ['a0306b', '#a0306b'],
    ['#abc', null],
    ['gold', null],
    ['rgb(1,2,3)', null],
]);

it('computes the WCAG contrast ratio', function () {
    expect(AccentColor::contrast('#000000', '#ffffff'))->toBe(21.0)
        ->and(AccentColor::contrast('#ffffff', '#ffffff'))->toBe(1.0)
        ->and(round(AccentColor::contrast('#7b5bd6', '#ffffff'), 2))->toBe(4.87);
});

it('picks black or white text on the accent with at least 4.5:1 for any colour', function () {
    mt_srand(20261206);

    foreach (range(1, 500) as $_) {
        $colour = sprintf('#%06x', mt_rand(0, 0xFFFFFF));
        $tokens = AccentColor::tokens($colour);

        expect(AccentColor::contrast($tokens->accent, $tokens->onAccent))->toBeGreaterThanOrEqual(4.5, $colour);
    }

    expect(AccentColor::tokens('#ffd400')->onAccent)->toBe('#000000')
        ->and(AccentColor::tokens('violet')->css())->toBe(':root{--accent:#7b5bd6;--accent-soft:#7b5bd61a;--on-accent:#ffffff}')
        // Пошкоджене збережене значення — типовий колір.
        ->and(AccentColor::tokens('<script>')->accent)->toBe('#7b5bd6');
});

it('accepts only custom colours dark enough for the white page', function () {
    expect(AccentColor::readableOnSurface('#a0306b'))->toBeTrue()
        ->and(AccentColor::readableOnSurface('#ffd6e7'))->toBeFalse()
        ->and(AccentColor::readableOnSurface('#ffd400'))->toBeFalse();
});

it('chooses the photo variant widths', function (int $width, array $widths) {
    expect(ImageProcessor::widths($width))->toBe($widths);
})->with([
    [1600, [320, 640, 1080, 1600]],
    [1200, [320, 640, 1080, 1200]],
    [640, [320, 640]],
    [500, [320, 500]],
    [320, [320]],
]);

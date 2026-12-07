<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Tenants\Data\AccentTokens;
use App\Modules\Tenants\Enums\AccentPreset;

/**
 * Колір акценту лендінгу (арх. 11.7): ключ пресету (AccentPreset) або власний HEX `#rrggbb`. Контраст — за WCAG 2.2
 * (відносна яскравість sRGB): текст на акценті — чорний або білий, що контрастніший (≥ 4,5:1 для будь-якого кольору);
 * власний колір має давати з білим тлом сторінки щонайменше MIN_SURFACE_CONTRAST, інакше кнопки й посилання
 * кольором акценту погано видно.
 */
final class AccentColor
{
    /** Мінімальний контраст власного кольору з білим тлом: WCAG для елементів інтерфейсу й великого тексту. */
    public const float MIN_SURFACE_CONTRAST = 3.0;

    public const string SURFACE = '#ffffff';

    private const string HEX = '/^#[0-9a-f]{6}$/D';

    /**
     * Нормалізоване значення з API: ключ пресету як є, HEX — у нижньому регістрі; null — не колір.
     */
    public static function normalize(string $value): ?string
    {
        $value = strtolower(trim($value));

        if (AccentPreset::tryFrom($value) !== null) {
            return $value;
        }

        if (preg_match('/^#?[0-9a-f]{6}$/D', $value) === 1) {
            return '#'.ltrim($value, '#');
        }

        return null;
    }

    /**
     * #rrggbb для збереженого значення; невідоме (пошкоджений рядок) — колір за замовчуванням.
     */
    public static function hex(?string $value): string
    {
        $preset = $value === null ? null : AccentPreset::tryFrom($value);

        if ($preset !== null) {
            return $preset->color();
        }

        return $value !== null && preg_match(self::HEX, $value) === 1 ? $value : AccentPreset::DEFAULT->color();
    }

    /** Чи досить контрастний колір з білим тлом (пресети — завжди). */
    public static function readableOnSurface(string $value): bool
    {
        return self::contrast(self::hex($value), self::SURFACE) >= self::MIN_SURFACE_CONTRAST;
    }

    public static function tokens(?string $value): AccentTokens
    {
        $accent = self::hex($value);
        $onAccent = self::contrast($accent, '#000000') > self::contrast($accent, '#ffffff') ? '#000000' : '#ffffff';

        return new AccentTokens($accent, $accent.'1a', $onAccent);
    }

    /** Коефіцієнт контрасту двох кольорів #rrggbb (1..21). */
    public static function contrast(string $a, string $b): float
    {
        [$light, $dark] = [max(self::luminance($a), self::luminance($b)), min(self::luminance($a), self::luminance($b))];

        return ($light + 0.05) / ($dark + 0.05);
    }

    /** Відносна яскравість sRGB (WCAG 2.2). */
    private static function luminance(string $hex): float
    {
        $channel = static function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel(substr($hex, 1, 2)) + 0.7152 * $channel(substr($hex, 3, 2)) + 0.0722 * $channel(substr($hex, 5, 2));
    }
}

<?php

namespace App\Modules\Tenants\Enums;

/**
 * 8 пресетів кольору акценту лендінгу (арх. 11.7); за замовчуванням — фіолетовий (ТЗ, «Кольорові схеми»). Усі мають
 * контраст ≥ 4,5:1 з білим тлом (тест), тож годяться й для тексту посилань. Значення — це ключі в API.
 */
enum AccentPreset: string
{
    case Violet = 'violet';
    case Plum = 'plum';
    case Pink = 'pink';
    case Raspberry = 'raspberry';
    case Terracotta = 'terracotta';
    case Green = 'green';
    case Teal = 'teal';
    case Blue = 'blue';

    public const self DEFAULT = self::Violet;

    /** #rrggbb. */
    public function color(): string
    {
        return match ($this) {
            self::Violet => '#7b5bd6',
            self::Plum => '#8e3a8c',
            self::Pink => '#c2307a',
            self::Raspberry => '#b8264a',
            self::Terracotta => '#b54a25',
            self::Green => '#2f7d4f',
            self::Teal => '#0e7c7b',
            self::Blue => '#2a62b8',
        };
    }
}

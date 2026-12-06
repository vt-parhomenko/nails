<?php

namespace App\Modules\Tenants\Enums;

/**
 * Фото лендінгу поза портфоліо (арх. 11.7): обкладинка (з неї ще й OG-зображення 1200×630) і аватар.
 */
enum LandingPhoto: string
{
    case Hero = 'hero';
    case Avatar = 'avatar';

    /** Чи потрібне OG-зображення для соцмереж і месенджерів. */
    public function withOg(): bool
    {
        return $this === self::Hero;
    }
}

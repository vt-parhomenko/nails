<?php

namespace App\Modules\Tenants\Data;

/**
 * CSS-токени акценту публічних сторінок (арх. 11.2, 11.7): --accent, --accent-soft (той самий колір з альфою 10 %) і
 * --on-accent (чорний або білий текст на акценті — той, що дає більший контраст, щонайменше 4,5:1). Їх підставляють
 * лендінг, сторінка запису й Mini App поверх значень resources/css/public.css.
 */
final readonly class AccentTokens
{
    public function __construct(
        public string $accent,
        public string $accentSoft,
        public string $onAccent,
    ) {}

    /**
     * Оголошення для :root. Значення — лише #rrggbb/#rrggbbaa, які зібрав сервер, тож екранувати нічого.
     */
    public function css(): string
    {
        return ":root{--accent:{$this->accent};--accent-soft:{$this->accentSoft};--on-accent:{$this->onAccent}}";
    }
}

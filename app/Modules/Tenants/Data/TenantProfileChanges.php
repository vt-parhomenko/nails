<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Tenants\Enums\AddressPrecision;
use App\Modules\Tenants\Enums\TenantMode;

/**
 * Зміни профілю з PATCH /tenant (арх. 7.4) за семантикою PATCH: є ключ — поле змінюється (null очищає), немає —
 * лишається як було. Значення вже перевірені й нормалізовані: телефон у E.164, ім'я Instagram, посилання Viber,
 * координати рядками з 6 знаками після крапки.
 */
final readonly class TenantProfileChanges
{
    /**
     * @param  array{slug?: string, name?: string, mode?: TenantMode, city?: string|null, address?: string|null, address_precision?: AddressPrecision, lat?: string|null, lng?: string|null}  $attributes
     * @param  array{phone_public?: string|null, instagram_username?: string|null, viber_url?: string|null}  $contacts
     */
    public function __construct(
        public array $attributes = [],
        public array $contacts = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->attributes === [] && $this->contacts === [];
    }
}

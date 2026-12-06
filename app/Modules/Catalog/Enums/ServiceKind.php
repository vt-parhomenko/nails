<?php

namespace App\Modules\Catalog\Enums;

/**
 * Тип послуги (арх. 4.3): основна, додаткова до основної, комбо зі своїх послуг.
 * У довіднику (catalog_services.default_kind) — лише main або addon; комбо майстер складає сам.
 */
enum ServiceKind: string
{
    case Main = 'main';

    case Addon = 'addon';

    case Combo = 'combo';

    /** Найменша тривалість (CHECK services_duration_check): додаткова може не додавати часу. */
    public function minDurationMin(): int
    {
        return $this === self::Addon ? 0 : 1;
    }

    /** До основної послуги й комбо можна пропонувати додаткові (service_addons). */
    public function acceptsAddons(): bool
    {
        return $this !== self::Addon;
    }

    /** Складова комбо — основна чи додаткова послуга, але не інше комбо. */
    public function canBeComboItem(): bool
    {
        return $this !== self::Combo;
    }
}

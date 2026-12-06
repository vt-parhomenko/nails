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
}

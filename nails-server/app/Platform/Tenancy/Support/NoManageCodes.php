<?php

namespace App\Platform\Tenancy\Support;

use App\Platform\Tenancy\Contracts\ManageCodeResolver;
use App\Platform\Tenancy\ResolvedManageCode;

/**
 * Закрита заглушка ядра тенантності: жоден код керування записом не знайдено (404). Модуль Booking замінює її
 * справжнім пошуком через appointment_by_manage_code() (DatabaseManageCodeResolver, задача 1.3.3).
 */
final class NoManageCodes implements ManageCodeResolver
{
    public function resolve(string $code): ?ResolvedManageCode
    {
        return null;
    }
}

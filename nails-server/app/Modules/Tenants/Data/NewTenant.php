<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Tenants\Enums\TenantMode;

/**
 * Вхідні дані tenant:create (арх. 14.7). Значення вже перевірені викликачем: slug — TenantSlug::isValid(),
 * телефон — нормалізований E.164, часовий пояс — ідентифікатор IANA. CHECK-обмеження БД тримають їх ще раз.
 */
final readonly class NewTenant
{
    public function __construct(
        public string $name,
        public string $slug,
        public TenantMode $mode,
        public string $timezone,
        public string $ownerPhoneE164,
        public ?string $ownerName = null,
    ) {}
}

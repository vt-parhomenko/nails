<?php

namespace App\Modules\Tenants\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Профіль тенанта змінився (PATCH /tenant, арх. 7.4): назва, режим, адреса чи публічні контакти. Після коміту:
 * purge сторінок тенанта (Listeners\PurgeTenantPages), з етапу 2 — ще й оновлення опису Telegram-бота (13.2).
 */
final readonly class TenantProfileChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $changed  змінені поля: slug, name, mode, city, address, address_precision, lat, lng, contacts
     *                                 ($slug — уже новий; старий — у TenantSlugChanged)
     */
    public function __construct(
        public string $tenantId,
        public string $slug,
        public array $changed,
    ) {}
}

<?php

namespace App\Modules\Tenants\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Лендінг опубліковано (POST /tenant/landing/publish, арх. 11.3, 11.7). Після коміту: purge лендінгу, сторінки запису
 * й входу Mini App (акцент) і /sitemap.xml (Listeners\PurgeTenantPages); з етапу 2 — ще й опис Telegram-бота (13.2).
 */
final readonly class LandingPublished implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $slug,
    ) {}
}

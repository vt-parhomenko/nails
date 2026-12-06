<?php

namespace App\Modules\Tenants\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Slug тенанта змінився (PATCH /tenant, арх. 11.3, 11.8): старий slug пішов у tenant_slug_history і віддає 301 на
 * новий. Після коміту — purge сторінок за старим slug і /sitemap.xml; з етапу 2 — оновлення кнопки меню бота
 * (ApplyTelegramBotProfile) і прохання змінити URL Main Mini App у BotFather.
 */
final readonly class TenantSlugChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $oldSlug,
        public string $newSlug,
    ) {}
}

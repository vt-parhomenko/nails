<?php

namespace App\Modules\Tenants\Listeners;

use App\Modules\Tenants\Events\TenantProfileChanged;
use App\Modules\Tenants\Support\TenantLinks;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Після зміни профілю — purge HTML сторінок, де він показаний (арх. 7.4, 11.3). Слухач синхронний (арх. 3.2):
 * сам purge робить задача черги, тож збій Cloudflare не впливає на відповідь PATCH /tenant.
 */
final readonly class PurgeTenantPages
{
    public function __construct(private Dispatcher $bus) {}

    public function handle(TenantProfileChanged $event): void
    {
        $this->bus->dispatch(new PurgeEdgeCache(TenantLinks::pagesWithProfile($event->slug)));
    }
}

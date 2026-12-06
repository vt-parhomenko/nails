<?php

namespace App\Modules\Tenants\Listeners;

use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Scheduling\Events\BookingRulesChanged;
use App\Modules\Tenants\Events\StaffChanged;
use App\Modules\Tenants\Events\TenantProfileChanged;
use App\Modules\Tenants\Events\TenantStatusChanged;
use App\Modules\Tenants\Support\TenantLinks;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Purge HTML сторінок тенанта після змін, які на них видно (арх. 7.4, 11.3): профілю (назва, адреса, контакти) і статусу
 * (призупинений тенант — 404) — лендінг, запис, вхід Mini App і політика; послуг і майстрів — лендінг, запис і вхід
 * Mini App; правил запису (мінімальний час і горизонт у bootstrap) — запис і вхід Mini App. Слухач синхронний (арх. 3.2): сам purge робить задача черги, тож
 * збій Cloudflare не впливає на відповідь API.
 */
final readonly class PurgeTenantPages
{
    public function __construct(private Dispatcher $bus) {}

    public function handle(TenantProfileChanged|ServicesChanged|BookingRulesChanged|StaffChanged|TenantStatusChanged $event): void
    {
        $urls = match (true) {
            $event instanceof TenantProfileChanged, $event instanceof TenantStatusChanged => TenantLinks::pagesWithProfile($event->slug),
            $event instanceof ServicesChanged, $event instanceof StaffChanged => TenantLinks::pagesWithServices($event->slug),
            $event instanceof BookingRulesChanged => TenantLinks::pagesWithBookingRules($event->slug),
        };

        $this->bus->dispatch(new PurgeEdgeCache($urls));
    }
}

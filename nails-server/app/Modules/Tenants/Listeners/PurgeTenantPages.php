<?php

namespace App\Modules\Tenants\Listeners;

use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Scheduling\Events\BookingRulesChanged;
use App\Modules\Tenants\Events\LandingChanged;
use App\Modules\Tenants\Events\LandingPublished;
use App\Modules\Tenants\Events\StaffChanged;
use App\Modules\Tenants\Events\TenantProfileChanged;
use App\Modules\Tenants\Events\TenantSlugChanged;
use App\Modules\Tenants\Events\TenantStatusChanged;
use App\Modules\Tenants\Support\TenantLinks;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Purge HTML сторінок тенанта після змін, які на них видно (арх. 7.4, 11.3): профілю (назва, адреса, контакти) і статусу
 * (призупинений тенант — 404) — лендінг, запис, вхід Mini App і політика; послуг і майстрів — лендінг, запис і вхід
 * Mini App; правил запису (мінімальний час і горизонт у bootstrap) — запис і вхід Mini App; публікації лендінгу
 * (1.3.1) — лендінг, запис і вхід Mini App (акцент) і /sitemap.xml; портфоліо й готових фото — лендінг; зміни slug —
 * сторінки за старим slug (тепер 301) і /sitemap.xml (нові адреси чистить TenantProfileChanged). Слухач синхронний
 * (арх. 3.2): сам purge робить задача черги, тож збій Cloudflare не впливає на відповідь API.
 */
final readonly class PurgeTenantPages
{
    public function __construct(private Dispatcher $bus) {}

    public function handle(TenantProfileChanged|ServicesChanged|BookingRulesChanged|StaffChanged|TenantStatusChanged|LandingPublished|LandingChanged|TenantSlugChanged $event): void
    {
        $urls = match (true) {
            $event instanceof TenantProfileChanged => TenantLinks::pagesWithProfile($event->slug),
            // Призупинений тенант зникає й з карти сайту (published_tenant_slugs() бере лише активних).
            $event instanceof TenantStatusChanged => [...TenantLinks::pagesWithProfile($event->slug), TenantLinks::sitemap()],
            $event instanceof ServicesChanged, $event instanceof StaffChanged => TenantLinks::pagesWithServices($event->slug),
            $event instanceof BookingRulesChanged => TenantLinks::pagesWithBookingRules($event->slug),
            $event instanceof LandingPublished => [...TenantLinks::pagesWithLanding($event->slug), TenantLinks::sitemap()],
            $event instanceof LandingChanged => [TenantLinks::landing($event->slug)],
            $event instanceof TenantSlugChanged => [...TenantLinks::pagesWithProfile($event->oldSlug), TenantLinks::sitemap()],
        };

        $this->bus->dispatch(new PurgeEdgeCache($urls));
    }
}

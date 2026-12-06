<?php

namespace App\Modules\Tenants;

use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Scheduling\Events\BookingRulesChanged;
use App\Modules\Tenants\Contracts\LandingDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Events\LandingChanged;
use App\Modules\Tenants\Events\LandingPublished;
use App\Modules\Tenants\Events\StaffChanged;
use App\Modules\Tenants\Events\TenantProfileChanged;
use App\Modules\Tenants\Events\TenantSlugChanged;
use App\Modules\Tenants\Events\TenantStatusChanged;
use App\Modules\Tenants\Listeners\PurgeTenantPages;
use App\Modules\Tenants\Support\DatabaseTenantSlugResolver;
use App\Modules\Tenants\Support\EloquentTenantDirectory;
use App\Modules\Tenants\Support\LandingViews;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Tenants (арх. 3.2): тенант і персонал, профіль і «Поділитись» (1.2.12), лендінг і портфоліо (1.3.1). Публікує
 * для інших модулів контракти TenantDirectory і LandingDirectory і замінює закриту заглушку NoTenantSlugs ядра
 * тенантності справжнім пошуком тенанта за slug (1.1.6, старі slug — 1.3.1).
 */
final class TenantsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читає дані поточного тенанта (RLS, TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(TenantDirectory::class, EloquentTenantDirectory::class);
        $this->app->scoped(LandingDirectory::class, LandingViews::class);

        // Без стану й без контексту тенанта: tenant_id_by_slug() викликається до транзакції (арх. 5.5).
        $this->app->bind(TenantSlugResolver::class, DatabaseTenantSlugResolver::class);
    }

    public function boot(): void
    {
        // Події — після коміту; слухач лише ставить purge у чергу (арх. 3.2, 11.3). Сторінки тенанта — тут, тож
        // і послуги (модуль Catalog), і правила запису (модуль Scheduling) чистить цей слухач. ScheduleChanged purge
        // не потребує: розкладу в кешованому HTML немає.
        Event::listen(TenantProfileChanged::class, PurgeTenantPages::class);
        Event::listen(ServicesChanged::class, PurgeTenantPages::class);
        Event::listen(BookingRulesChanged::class, PurgeTenantPages::class);
        Event::listen(StaffChanged::class, PurgeTenantPages::class);
        Event::listen(TenantStatusChanged::class, PurgeTenantPages::class);
        Event::listen(LandingPublished::class, PurgeTenantPages::class);
        Event::listen(LandingChanged::class, PurgeTenantPages::class);
        Event::listen(TenantSlugChanged::class, PurgeTenantPages::class);
    }
}

<?php

namespace App\Modules\Tenants;

use App\Modules\Catalog\Events\ServicesChanged;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Events\TenantProfileChanged;
use App\Modules\Tenants\Listeners\PurgeTenantPages;
use App\Modules\Tenants\Support\DatabaseTenantSlugResolver;
use App\Modules\Tenants\Support\EloquentTenantDirectory;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Tenants (арх. 3.2): тенант і персонал, профіль і «Поділитись» (1.2.12). Публікує для інших модулів контракт
 * TenantDirectory і замінює закриту заглушку NoTenantSlugs ядра тенантності справжнім пошуком тенанта за slug (1.1.6).
 */
final class TenantsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читає дані поточного тенанта (RLS, TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(TenantDirectory::class, EloquentTenantDirectory::class);

        // Без стану й без контексту тенанта: tenant_id_by_slug() викликається до транзакції (арх. 5.5).
        $this->app->bind(TenantSlugResolver::class, DatabaseTenantSlugResolver::class);
    }

    public function boot(): void
    {
        // Події — після коміту; слухач лише ставить purge у чергу (арх. 3.2, 11.3). Сторінки тенанта — тут, тож
        // і послуги (подія модуля Catalog) чистить цей слухач.
        Event::listen(TenantProfileChanged::class, PurgeTenantPages::class);
        Event::listen(ServicesChanged::class, PurgeTenantPages::class);
    }
}

<?php

namespace App\Modules\Tenants;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Support\DatabaseTenantSlugResolver;
use App\Modules\Tenants\Support\EloquentTenantDirectory;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Tenants (арх. 3.2): тенант і персонал. Публікує для інших модулів контракт TenantDirectory
 * і замінює закриту заглушку NoTenantSlugs ядра тенантності справжнім пошуком тенанта за slug (1.1.6).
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
}

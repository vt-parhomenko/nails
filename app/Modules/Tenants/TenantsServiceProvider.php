<?php

namespace App\Modules\Tenants;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Support\EloquentTenantDirectory;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Tenants (арх. 3.2): тенант і персонал. Публікує для інших модулів контракт TenantDirectory.
 */
final class TenantsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читає дані поточного тенанта (RLS, TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(TenantDirectory::class, EloquentTenantDirectory::class);
    }
}

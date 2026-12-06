<?php

namespace App\Modules\Catalog;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Support\EloquentServiceDirectory;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Catalog (арх. 3.2): довідник і послуги тенанта. Публікує для інших модулів контракт послуг.
 */
final class CatalogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читає дані поточного тенанта (TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(ServiceDirectory::class, EloquentServiceDirectory::class);
    }
}

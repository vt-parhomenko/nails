<?php

namespace App\Modules\Clients;

use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Clients\Support\EloquentClientDirectory;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Clients (арх. 3.2): клієнти, згоди. Публікує для інших модулів контракт ClientDirectory.
 */
final class ClientsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читає дані поточного тенанта (RLS, TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(ClientDirectory::class, EloquentClientDirectory::class);
    }
}

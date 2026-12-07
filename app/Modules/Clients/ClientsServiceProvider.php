<?php

namespace App\Modules\Clients;

use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Clients\Contracts\ClientMatcher;
use App\Modules\Clients\Contracts\ConsentTexts;
use App\Modules\Clients\Support\EloquentClientDirectory;
use App\Modules\Clients\Support\EloquentConsentTexts;
use App\Modules\Clients\Support\RankedClientMatcher;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Clients (арх. 3.2): клієнти, згоди. Публікує для інших модулів контракти ClientDirectory і ConsentTexts.
 */
final class ClientsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читають дані поточного тенанта (RLS, TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(ClientDirectory::class, EloquentClientDirectory::class);
        $this->app->scoped(ClientMatcher::class, RankedClientMatcher::class);
        $this->app->scoped(ConsentTexts::class, EloquentConsentTexts::class);
    }
}

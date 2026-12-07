<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Дашборд Horizon поза середовищем local закритий.
     *
     * На сервері /horizon стоїть за Cloudflare Access, а gate має перевіряти JWT
     * Cf-Access-Jwt-Assertion (арх. 14.1). Поки цієї перевірки немає, доступ не надається нікому.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', static fn (mixed $user = null): bool => false);
    }
}

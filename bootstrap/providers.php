<?php

use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Ops\OpsServiceProvider;
use App\Platform\Tenancy\TenancyServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    // Ядро тенантності реєструє закриті заглушки контрактів; модулі після нього замінюють їх справжніми.
    TenancyServiceProvider::class,
    IdentityServiceProvider::class,
    OpsServiceProvider::class,
    AppServiceProvider::class,
    HorizonServiceProvider::class,
];

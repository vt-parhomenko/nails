<?php

use App\Modules\Ai\AiServiceProvider;
use App\Modules\Billing\BillingServiceProvider;
use App\Modules\Booking\BookingServiceProvider;
use App\Modules\Catalog\CatalogServiceProvider;
use App\Modules\Clients\ClientsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Messaging\MessagingServiceProvider;
use App\Modules\Notifications\NotificationsServiceProvider;
use App\Modules\Ops\OpsServiceProvider;
use App\Modules\Reporting\ReportingServiceProvider;
use App\Modules\Scheduling\SchedulingServiceProvider;
use App\Modules\Tenants\TenantsServiceProvider;
use App\Platform\Realtime\RealtimeServiceProvider;
use App\Platform\Tenancy\TenancyServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    // Ядро тенантності реєструє закриті заглушки контрактів; модулі після нього замінюють їх справжніми.
    TenancyServiceProvider::class,
    RealtimeServiceProvider::class,
    IdentityServiceProvider::class,
    TenantsServiceProvider::class,
    CatalogServiceProvider::class,
    ClientsServiceProvider::class,
    SchedulingServiceProvider::class,
    BookingServiceProvider::class,
    ReportingServiceProvider::class,
    BillingServiceProvider::class,
    AiServiceProvider::class,
    NotificationsServiceProvider::class,
    MessagingServiceProvider::class,
    OpsServiceProvider::class,
    AppServiceProvider::class,
    HorizonServiceProvider::class,
];

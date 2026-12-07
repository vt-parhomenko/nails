<?php

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Contracts\ChannelAccountResolver;
use App\Platform\Tenancy\Contracts\ManageCodeResolver;
use App\Platform\Tenancy\Contracts\MembershipResolver;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\Database\RlsMacros;
use App\Platform\Tenancy\Jobs\RunAsTenant;
use App\Platform\Tenancy\Listeners\ResetDbOnLifecycle;
use App\Platform\Tenancy\Support\DenyAllMemberships;
use App\Platform\Tenancy\Support\NoChannelAccounts;
use App\Platform\Tenancy\Support\NoManageCodes;
use App\Platform\Tenancy\Support\NoTenantSlugs;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;

/**
 * Ядро тенантності (арх. 5.4). TenantContext і TenantDb — #[Scoped] (атрибут на класі),
 * тож окремої реєстрації не потребують.
 */
final class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Закриті заглушки. Справжні реалізації реєструють модулі: Identity (членство), Tenants (slug, 1.1.6) і Booking
        // (код керування записом, 1.3.3).
        $this->app->bindIf(MembershipResolver::class, DenyAllMemberships::class);
        $this->app->bindIf(TenantSlugResolver::class, NoTenantSlugs::class);
        $this->app->bindIf(ManageCodeResolver::class, NoManageCodes::class);
        $this->app->bindIf(ChannelAccountResolver::class, NoChannelAccounts::class);
    }

    public function boot(): void
    {
        RlsMacros::register();

        // Кожне виконання задачі чи команди (з черги, dispatchSync, dispatchNow) проходить через RunAsTenant.
        // pipeThrough() замінює весь список пайпів: інші глобальні пайпи додавати сюди ж.
        $this->app->make(Dispatcher::class)->pipeThrough([RunAsTenant::class]);

        Event::listen([
            RequestReceived::class,
            RequestTerminated::class,
            TaskReceived::class,
            TickReceived::class,
            Looping::class,
            JobProcessing::class,
        ], ResetDbOnLifecycle::class);
    }
}

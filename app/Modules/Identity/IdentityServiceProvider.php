<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Listeners\RenewStaffToken;
use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ActiveMembershipResolver;
use App\Modules\Identity\Support\EloquentMemberDirectory;
use App\Platform\Tenancy\Contracts\MembershipResolver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\Sanctum;

/**
 * Модуль Identity (арх. 3.2): користувачі, членства, токени доступу, вхід майстра.
 *
 * Реєструється після TenancyServiceProvider (bootstrap/providers.php) і замінює його закриту заглушку
 * DenyAllMemberships справжньою перевіркою членства.
 */
final class IdentityServiceProvider extends ServiceProvider
{
    /** Ліміт POST /api/v1/auth/token з однієї IP-адреси (арх. 7.10): спроби на код обмежує сам LoginCodes. */
    public const string AUTH_TOKEN_LIMITER = 'auth-token';

    public function register(): void
    {
        $this->app->bind(MembershipResolver::class, ActiveMembershipResolver::class);

        // Читає TenantContext поточного запиту, тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(MemberDirectory::class, EloquentMemberDirectory::class);
    }

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // personal_access_tokens.tokenable_type зберігає аліас, а не ім'я класу (morph map обов'язкова, AppServiceProvider).
        Relation::morphMap(['user' => User::class]);

        Event::listen(TokenAuthenticated::class, RenewStaffToken::class);

        RateLimiter::for(self::AUTH_TOKEN_LIMITER, fn (Request $request): Limit => Limit::perMinutes(
            (int) config('auth.staff_tokens.login_attempts_window_minutes', 15),
            (int) config('auth.staff_tokens.login_attempts_per_ip', 10),
        )->by((string) $request->ip()));
    }
}

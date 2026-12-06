<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Models\PersonalAccessToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\ActiveMembershipResolver;
use App\Platform\Tenancy\Contracts\MembershipResolver;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

/**
 * Модуль Identity (арх. 3.2): користувачі, членства, токени доступу.
 *
 * Реєструється після TenancyServiceProvider (bootstrap/providers.php) і замінює його закриту заглушку
 * DenyAllMemberships справжньою перевіркою членства.
 */
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MembershipResolver::class, ActiveMembershipResolver::class);
    }

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // personal_access_tokens.tokenable_type зберігає аліас, а не ім'я класу (morph map обов'язкова, AppServiceProvider).
        Relation::morphMap(['user' => User::class]);
    }
}

<?php

namespace App\Platform\Tenancy\Contracts;

/**
 * Користувач, автентифікований токеном доступу. Модель користувача (App\Modules\Identity\Models\User)
 * реалізує цей інтерфейс через трейт Sanctum HasApiTokens, а сам токен — TenantScopedToken.
 */
interface TokenAuthenticatable
{
    /**
     * @return mixed поточний токен (для tenant.token він має реалізувати TenantScopedToken)
     */
    public function currentAccessToken();
}

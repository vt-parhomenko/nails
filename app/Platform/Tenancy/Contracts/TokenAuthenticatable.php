<?php

namespace App\Platform\Tenancy\Contracts;

/**
 * Користувач, автентифікований токеном доступу. Модель користувача (задачі 1.1.3, 1.1.8) реалізує
 * цей інтерфейс через трейт Sanctum HasApiTokens, а сам токен — TenantScopedToken.
 */
interface TokenAuthenticatable
{
    /**
     * @return mixed поточний токен (для tenant.token він має реалізувати TenantScopedToken)
     */
    public function currentAccessToken();
}

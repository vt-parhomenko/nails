<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Contracts\TenantScopedToken;
use App\Platform\Tenancy\Contracts\TokenAuthenticatable;
use Illuminate\Auth\GenericUser;

/**
 * Користувач, автентифікований токеном (як модель з HasApiTokens Sanctum).
 */
final class FakeTokenUser extends GenericUser implements TokenAuthenticatable
{
    public function __construct(string $id, private readonly ?TenantScopedToken $token)
    {
        parent::__construct(['id' => $id]);
    }

    public function currentAccessToken(): ?TenantScopedToken
    {
        return $this->token;
    }
}

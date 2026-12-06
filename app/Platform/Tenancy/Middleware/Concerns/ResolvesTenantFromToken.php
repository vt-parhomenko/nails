<?php

namespace App\Platform\Tenancy\Middleware\Concerns;

use App\Platform\Tenancy\Contracts\TenantScopedToken;
use App\Platform\Tenancy\Contracts\TokenAuthenticatable;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Тенант API майстра береться з токена (personal_access_tokens.tenant_id), а не із заголовків
 * чи параметрів запиту (арх. 5.5). Користувача автентифікує auth:sanctum раніше в ланцюжку.
 */
trait ResolvesTenantFromToken
{
    /**
     * @return array{Authenticatable, string}
     */
    private function tenantFromToken(Request $request): array
    {
        // Larastan виводить тип із конфігурації auth (App\Modules\Identity\Models\User), а тут потрібен будь-який Authenticatable.
        /** @var Authenticatable|null $user */
        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            throw new HttpException(401, 'Unauthenticated.');
        }

        $token = $user instanceof TokenAuthenticatable ? $user->currentAccessToken() : null;
        $tenantId = $token instanceof TenantScopedToken ? $token->tenantId() : null;

        if ($tenantId === null || ! TenantContext::isValidId($tenantId)) {
            throw new HttpException(401, 'The access token is not bound to a tenant.');
        }

        return [$user, $tenantId];
    }
}

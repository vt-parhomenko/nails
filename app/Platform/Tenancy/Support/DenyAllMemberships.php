<?php

namespace App\Platform\Tenancy\Support;

use App\Platform\Tenancy\Contracts\MembershipResolver;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Заглушка за замовчуванням: доступу немає ні в кого. Модуль Identity замінює її справжньою перевіркою
 * (IdentityServiceProvider); заглушка лишається запобіжником, якщо модуль не зареєстровано.
 */
final class DenyAllMemberships implements MembershipResolver
{
    public function activeMembershipId(string $tenantId, Authenticatable $user): ?string
    {
        return null;
    }
}

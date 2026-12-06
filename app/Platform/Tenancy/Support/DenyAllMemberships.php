<?php

namespace App\Platform\Tenancy\Support;

use App\Platform\Tenancy\Contracts\MembershipResolver;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Заглушка за замовчуванням: доступу немає ні в кого (закрито, доки модуль Identity не зареєструє
 * справжню перевірку членства в задачах 1.1.3 і 1.1.8).
 */
final class DenyAllMemberships implements MembershipResolver
{
    public function activeMembershipId(string $tenantId, Authenticatable $user): ?string
    {
        return null;
    }
}

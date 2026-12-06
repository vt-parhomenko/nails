<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Enums\MembershipStatus;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Platform\Tenancy\Contracts\MembershipResolver;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Справжня перевірка членства для tenant.token і tenant.manual (арх. 5.5) замість заглушки DenyAllMemberships.
 *
 * Доступ є, лише якщо користувач не вимкнений (users.disabled_at) і має членство зі статусом active
 * саме в цьому тенанті. Інші типи автентифікованих (клієнтські ідентичності Mini App) членства не мають.
 */
final class ActiveMembershipResolver implements MembershipResolver
{
    public function activeMembershipId(string $tenantId, Authenticatable $user): ?string
    {
        if (! $user instanceof User || $user->isDisabled()) {
            return null;
        }

        $membershipId = TenantMembership::query()
            ->where('user_id', $user->getKey())
            ->where('tenant_id', $tenantId)
            ->where('status', MembershipStatus::Active)
            ->value('id');

        return is_string($membershipId) ? $membershipId : null;
    }
}

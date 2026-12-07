<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Enums\MembershipStatus;
use App\Modules\Identity\Http\Problems\TenantSuspended;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Platform\Tenancy\Contracts\MembershipResolver;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Справжня перевірка членства для tenant.token і tenant.manual (арх. 5.5) замість заглушки DenyAllMemberships.
 * Викликається вже в транзакції тенанта, тож тенант і майстер читаються через TenantDirectory під RLS.
 *
 * Доступ є, лише якщо користувач не вимкнений (users.disabled_at), має членство зі статусом active саме в цьому
 * тенанті, а майстер цього членства активний (вимкнений власником майстер у застосунок не входить, 1.2.9). Інші типи
 * автентифікованих (клієнтські ідентичності Mini App) членства не мають. Призупинений тенант (tenant:suspend) —
 * 403 tenant_suspended, а не просто відмова: застосунок показує окремий текст.
 */
final readonly class ActiveMembershipResolver implements MembershipResolver
{
    public function __construct(private TenantDirectory $tenants) {}

    /**
     * @throws TenantSuspended
     */
    public function activeMembershipId(string $tenantId, Authenticatable $user): ?string
    {
        if (! $user instanceof User || $user->isDisabled()) {
            return null;
        }

        $membership = TenantMembership::query()
            ->where('user_id', $user->getKey())
            ->where('tenant_id', $tenantId)
            ->where('status', MembershipStatus::Active)
            ->first(['id', 'staff_id']);

        if ($membership === null) {
            return null;
        }

        if ($this->tenants->status($tenantId) === TenantStatus::Suspended) {
            throw new TenantSuspended;
        }

        return $this->tenants->staffMember($membership->staff_id)?->isActive === true ? $membership->id : null;
    }
}

<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Identity\Enums\MembershipStatus;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Platform\Tenancy\ActorType;
use App\Platform\Tenancy\TenantContext;

/**
 * Членство з TenantContext. tenant_memberships — глобальна таблиця без RLS, тож запит явно фільтрує
 * і за id членства, і за поточним тенантом (арх. 4.12).
 */
final class EloquentMemberDirectory implements MemberDirectory
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDirectory $tenants,
    ) {}

    public function current(): ?Member
    {
        $actor = $this->context->actor();
        $tenantId = $this->context->tenantId();

        if ($tenantId === null || $actor === null || $actor->type !== ActorType::Membership || $actor->id === null) {
            return null;
        }

        $membership = TenantMembership::query()
            ->whereKey($actor->id)
            ->where('tenant_id', $tenantId)
            ->where('status', MembershipStatus::Active)
            ->first();

        return $membership === null ? null : new Member(
            id: $membership->id,
            tenantId: $membership->tenant_id,
            userId: $membership->user_id,
            role: $membership->role,
            staffId: $membership->staff_id,
        );
    }

    public function active(string $tenantId, string $userId): ?Member
    {
        $user = User::query()->find($userId);

        if ($user === null || $user->isDisabled() || $this->tenants->status($tenantId) !== TenantStatus::Active) {
            return null;
        }

        $membership = TenantMembership::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', MembershipStatus::Active)
            ->first();

        if ($membership === null || $this->tenants->staffMember($membership->staff_id)?->isActive !== true) {
            return null;
        }

        return new Member(
            id: $membership->id,
            tenantId: $membership->tenant_id,
            userId: $membership->user_id,
            role: $membership->role,
            staffId: $membership->staff_id,
        );
    }

    public function activeMembers(string $tenantId): array
    {
        if ($this->tenants->status($tenantId) !== TenantStatus::Active) {
            return [];
        }

        $members = [];

        $memberships = TenantMembership::query()
            ->where('tenant_id', $tenantId)
            ->where('status', MembershipStatus::Active)
            ->whereHas('user', fn ($users) => $users->whereNull('disabled_at'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($memberships as $membership) {
            if ($this->tenants->staffMember($membership->staff_id)?->isActive !== true) {
                continue;
            }

            $members[] = new Member(
                id: $membership->id,
                tenantId: $membership->tenant_id,
                userId: $membership->user_id,
                role: $membership->role,
                staffId: $membership->staff_id,
            );
        }

        return $members;
    }

    public function activeOwnerUserIds(string $tenantId): array
    {
        /** @var list<string> */
        return TenantMembership::query()
            ->where('tenant_id', $tenantId)
            ->where('role', MembershipRole::Owner)
            ->where('status', MembershipStatus::Active)
            ->whereHas('user', fn ($users) => $users->whereNull('disabled_at'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
    }
}

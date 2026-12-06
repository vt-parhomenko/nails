<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Identity\Enums\MembershipStatus;
use App\Modules\Identity\Models\TenantMembership;
use App\Platform\Tenancy\ActorType;
use App\Platform\Tenancy\TenantContext;

/**
 * Членство з TenantContext. tenant_memberships — глобальна таблиця без RLS, тож запит явно фільтрує
 * і за id членства, і за поточним тенантом (арх. 4.12).
 */
final class EloquentMemberDirectory implements MemberDirectory
{
    public function __construct(private readonly TenantContext $context) {}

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

<?php

namespace App\Modules\Identity\Data;

use App\Modules\Identity\Enums\MembershipRole;

/**
 * Учасник тенанта, від імені якого йде запит API майстра (членство з TenantContext).
 *
 * Видимість у студії (арх. 5.6) у v0 зведено до одного правила: власник бачить записи й розклад усіх майстрів,
 * майстер — лише свої (staffId). Повні Policies і скоуп VisibleToActor — задача 1.2.9.
 */
final readonly class Member
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $userId,
        public MembershipRole $role,
        public string $staffId,
    ) {}

    public function isOwner(): bool
    {
        return $this->role === MembershipRole::Owner;
    }

    public function canSeeStaff(string $staffId): bool
    {
        return $this->isOwner() || $staffId === $this->staffId;
    }
}

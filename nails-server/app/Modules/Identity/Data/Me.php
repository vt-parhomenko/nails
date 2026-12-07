<?php

namespace App\Modules\Identity\Data;

use App\Modules\Identity\Enums\MembershipRole;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Data\TenantProfile;

/**
 * Відповідь GET /api/v1/me (арх. 7.4, 10.8): користувач, поточний тенант, роль і майстри, яких він бачить.
 */
final readonly class Me
{
    /**
     * @param  list<StaffMember>  $staff  власник — усі активні майстри; майстер — лише свій запис
     */
    public function __construct(
        public string $userId,
        public ?string $userName,
        public string $phoneE164,
        public TenantProfile $tenant,
        public MembershipRole $role,
        public string $staffId,
        public array $staff,
    ) {}
}

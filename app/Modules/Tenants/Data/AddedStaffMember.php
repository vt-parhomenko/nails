<?php

namespace App\Modules\Tenants\Data;

/**
 * Підсумок tenant:staff:add (арх. 14.7): новий майстер, його користувач і членство, і чи перейшов тенант у режим студії.
 */
final readonly class AddedStaffMember
{
    public function __construct(
        public string $staffId,
        public string $userId,
        public bool $userCreated,
        public string $membershipId,
        public bool $switchedToStudio,
    ) {}
}

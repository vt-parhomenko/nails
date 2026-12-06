<?php

namespace App\Modules\Tenants\Policies;

use App\Modules\Identity\Data\Member;

/**
 * Права на профіль тенанта й персонал (арх. 5.6, задача 1.2.9): профіль і «Поділитись» бачать усі учасники, профіль
 * змінює власник; список майстрів власнику — усі, майстру студії — лише він сам; майстрів змінює власник.
 */
final class TenantPolicy
{
    public function updateProfile(Member $member): bool
    {
        return $member->isOwner();
    }

    /** Картка майстра $staffId. */
    public function viewStaff(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Змінити майстра: ім'я, порядок, онлайн-запис, активність. */
    public function manageStaff(Member $member): bool
    {
        return $member->isOwner();
    }
}

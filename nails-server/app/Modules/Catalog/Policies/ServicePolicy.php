<?php

namespace App\Modules\Catalog\Policies;

use App\Modules\Identity\Data\Member;

/**
 * Права на послуги в студії (арх. 5.6, задача 1.2.9): послуги спільні на студію — бачать усі учасники, змінює
 * власник; ціни й тривалості майстра бачить власник і сам майстер, змінює власник.
 */
final class ServicePolicy
{
    /** Створювати, змінювати й видаляти послуги, їхній склад, додаткові й розмовні назви. */
    public function manage(Member $member): bool
    {
        return $member->isOwner();
    }

    /** Послуги майстра $staffId (`GET /staff/{id}/services`). */
    public function viewStaffServices(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Змінити послуги майстра (`PUT /staff/{id}/services`). */
    public function updateStaffServices(Member $member): bool
    {
        return $member->isOwner();
    }
}

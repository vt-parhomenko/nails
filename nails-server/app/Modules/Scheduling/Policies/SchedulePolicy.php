<?php

namespace App\Modules\Scheduling\Policies;

use App\Modules\Identity\Data\Member;

/**
 * Права на розклад, вікна й правила запису в студії (арх. 5.6, задача 1.2.9): графік майстра бачить і змінює
 * власник (будь-якого) і сам майстер; календар усіх майстрів і «будь-який майстер» у вікнах — лише власник; правила
 * запису діють на всю студію — змінює лише власник.
 */
final class SchedulePolicy
{
    /** Графік, календар і вікна майстра $staffId. */
    public function view(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Змінити графік майстра $staffId (шаблон, винятки). */
    public function update(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Календар усіх майстрів і вікна «будь-якого майстра». */
    public function viewAllStaff(Member $member): bool
    {
        return $member->isOwner();
    }

    /** Змінити правила запису й періоди. */
    public function updateBookingRules(Member $member): bool
    {
        return $member->isOwner();
    }
}

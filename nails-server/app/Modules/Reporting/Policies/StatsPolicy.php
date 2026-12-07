<?php

namespace App\Modules\Reporting\Policies;

use App\Modules\Identity\Data\Member;

/**
 * Права на статистику в студії (арх. 5.6, 10.4, задача 1.2.10): власник бачить статистику всієї студії й будь-якого
 * майстра (розріз за майстрами), майстер студії — лише свою (чужий майстер у запиті — 403).
 */
final class StatsPolicy
{
    /** Статистика майстра $staffId (фільтр `staff`). */
    public function view(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Статистика всіх майстрів разом; хто не може — бачить лише свою. */
    public function viewAllStaff(Member $member): bool
    {
        return $member->staffScope() === null;
    }
}

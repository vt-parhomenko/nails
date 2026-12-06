<?php

namespace App\Modules\Booking\Policies;

use App\Modules\Identity\Data\Member;

/**
 * Права на записи в студії (арх. 5.6, задача 1.2.9): власник бачить і змінює записи всіх майстрів, майстер — лише
 * свої (чужий запис для нього — 404, чужий майстер у запиті — 403). Списки обмежує скоуп
 * Booking\Support\VisibleToActor. Ті самі правила діятимуть для інструментів агента (арх. 8.5.3).
 */
final class AppointmentPolicy
{
    /** Бачити запис майстра $staffId (картка, дії, перенесення його запису). */
    public function view(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Список записів майстра $staffId (фільтр `staff`). */
    public function list(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Записати чи перенести запис до майстра $staffId. */
    public function bookFor(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }
}

<?php

namespace App\Modules\Ai\Policies;

use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Identity\Data\Member;

/**
 * Права на журнал дій у студії (арх. 5.6, 8.5.6, задача 1.6.6): власниця бачить усі дії тенанта — свої, майстрів,
 * помічника, клієнток, системи й служби підтримки; майстер студії — лише свої (сам чи через помічника). Відкотити план
 * помічника може лише той, хто давав команду (як POST /agent/plans/{id}/undo: чужий план — 404).
 */
final class ActionLogPolicy
{
    /** Усі дії тенанта; хто не може — бачить лише свої. */
    public function viewAll(Member $member): bool
    {
        return $member->staffScope() === null;
    }

    /** Фільтр `staff`: дії майстра $staffId (чужий для майстра студії — 403). */
    public function viewStaff(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }

    /** Фільтр `plan`: зміни плану (власниця — будь-якого, майстер — лише свого). */
    public function viewPlan(Member $member, ActionPlan $plan): bool
    {
        return $this->viewAll($member) || $plan->userId === $member->userId;
    }

    /** Відкат плану з журналу. */
    public function undo(Member $member, ActionPlan $plan): bool
    {
        return $plan->userId === $member->userId;
    }
}

<?php

namespace App\Modules\Messaging\Policies;

use App\Modules\Identity\Data\Member;

/**
 * Права на скриньку розмов у студії (арх. 5.6; задача 2.1.3). Які розмови учасник бачить, вирішує ConversationAccess
 * (власниця — усі, майстер — розмови своїх клієнток); бачити розмову — значить і відповідати в ній, і керувати паузою AI.
 */
final class ConversationPolicy
{
    /** Фільтр `staff`: розмови клієнток майстра $staffId (чужий для майстра студії — 403). */
    public function viewStaff(Member $member, string $staffId): bool
    {
        return $member->canSeeStaff($staffId);
    }
}

<?php

namespace App\Modules\Clients\Policies;

use App\Modules\Identity\Data\Member;

/**
 * Права на клієнтів у студії (арх. 5.6). Що учасник бачить, вирішує скоуп VisibleToActor (власник — усіх, майстер —
 * клієнтів зі своїми записами й створених ним); бачити — значить і змінювати картку. Дії, що зачіпають усю студію
 * (чорний список діє на запис до будь-якого майстра, склейка переносить чужі записи), — лише власник (у соло єдиний
 * учасник — власник) [П].
 */
final class ClientPolicy
{
    public function create(Member $member): bool
    {
        return true;
    }

    public function block(Member $member): bool
    {
        return $member->isOwner();
    }

    public function merge(Member $member): bool
    {
        return $member->isOwner();
    }

    /** Прив'язати чи роз'єднати ідентичність каналу (задача 2.1.1) — як склейка: зачіпає записи клієнта в каналі. */
    public function linkChannel(Member $member): bool
    {
        return $member->isOwner();
    }
}

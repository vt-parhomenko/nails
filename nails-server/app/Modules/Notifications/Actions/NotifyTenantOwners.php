<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Notifications\Data\StaffNotice;
use Illuminate\Database\Connection;

/**
 * Сповіщення власниці тенанта (соло-майстер і є власницею; у студії — власниці, арх. 9.3, 9.5): запис у стрічці
 * staff_notifications кожній активній власниці, realtime і push після коміту (NotifyStaffMembers). Повтор із тим самим
 * dedupe_key нічого не додає й push не шле.
 *
 * @return int скільки записів стрічки додано
 */
final readonly class NotifyTenantOwners
{
    public function __construct(private MemberDirectory $members, private NotifyStaffMembers $notify) {}

    public function handle(Connection $db, string $tenantId, StaffNotice $notice): int
    {
        return $this->notify->handle($db, $tenantId, $this->members->activeOwnerUserIds($tenantId), $notice);
    }
}

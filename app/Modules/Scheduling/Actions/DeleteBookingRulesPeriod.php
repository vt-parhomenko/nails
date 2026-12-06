<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Exceptions\BookingRulesPeriodNotFound;
use App\Modules\Scheduling\Support\BookingRulesRows;
use App\Modules\Scheduling\Support\BookingRulesSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;

/**
 * Видалення періоду правил запису (DELETE /booking-rules/periods/{id}, арх. 4.4): його дати повертаються до
 * загальних правил. Ексклюзивний key(tenant, 'rules') (арх. 6.5); знімок — в action_log
 * (booking_rules_period.delete); calendar_version++ і BookingRulesChanged після коміту.
 */
#[Scoped]
final readonly class DeleteBookingRulesPeriod
{
    public function __construct(
        private TenantLocks $locks,
        private BookingRulesSideEffects $effects,
    ) {}

    /**
     * @throws BookingRulesPeriodNotFound
     */
    public function handle(Connection $db, string $tenantId, string $periodId, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $this->locks->rulesExclusive($db);
        $row = BookingRulesRows::lockPeriod($db, $tenantId, $periodId);
        $before = BookingRulesRows::periodState($row);

        $db->table('booking_rules')->where('tenant_id', $tenantId)->where('id', $periodId)->delete();

        ActionLog::record($db, $tenantId, $actor, $actorId, entityType: 'booking_rules', entityId: $periodId,
            operation: 'booking_rules_period.delete', before: $before, userId: $userId);

        $this->effects->changed($db, $tenantId);
    }
}

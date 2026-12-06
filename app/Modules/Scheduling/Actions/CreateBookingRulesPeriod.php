<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Data\BookingRulesPeriodChanges;
use App\Modules\Scheduling\Support\BookingRuleFields;
use App\Modules\Scheduling\Support\BookingRulesRows;
use App\Modules\Scheduling\Support\BookingRulesSideEffects;
use App\Modules\Scheduling\Support\ScheduleValidation;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Період з іншими правилами запису (POST /booking-rules/periods, арх. 4.4, 7.4): на дати date_from–date_to (без
 * date_to — безстроково) діють задані поля, решта (null) успадковується із загальних правил. Нагадування — лише
 * в загальних правилах.
 *
 * - Початок — не раніше сьогодні; хоча б одне правило задано; періоди не перетинаються (перевірка під ексклюзивним
 *   key(tenant, 'rules'), EXCLUDE у БД — запобіжник).
 * - action_log (booking_rules_period.create), calendar_version++ і BookingRulesChanged після коміту.
 */
#[Scoped]
final readonly class CreateBookingRulesPeriod
{
    public function __construct(
        private TenantDirectory $tenants,
        private TenantLocks $locks,
        private BookingRulesSideEffects $effects,
    ) {}

    /**
     * @return string id періоду
     *
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, BookingRulesPeriodChanges $period, ActorKind $actor, ?string $actorId, ?string $userId = null): string
    {
        $today = ScheduleValidation::today($this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.'));

        if (! is_string($period->attributes['date_from'] ?? null)) {
            throw new LogicException('A booking rules period needs date_from.');
        }

        $dateTo = $period->attributes['date_to'] ?? null;
        $state = ['date_from' => $period->attributes['date_from'], 'date_to' => is_string($dateTo) ? $dateTo : null];

        foreach (BookingRuleFields::PERIOD as $column) {
            $state[$column] = BookingRuleFields::normalize($column, $period->attributes[$column] ?? null);
        }

        ScheduleValidation::assertUpcoming((string) $state['date_from'], $today, 'date_from');

        $this->locks->rulesExclusive($db);
        BookingRulesRows::assertPeriod($db, $tenantId, $state);

        $id = (string) $db->table('booking_rules')->insertGetId([
            'tenant_id' => $tenantId,
            ...$state,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record($db, $tenantId, $actor, $actorId, entityType: 'booking_rules', entityId: $id,
            operation: 'booking_rules_period.create', after: $state, versionAfter: 1, userId: $userId);

        $this->effects->changed($db, $tenantId);

        return $id;
    }
}

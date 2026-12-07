<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Data\BookingRulesPeriodChanges;
use App\Modules\Scheduling\Exceptions\BookingRulesPeriodNotFound;
use App\Modules\Scheduling\Support\BookingRuleFields;
use App\Modules\Scheduling\Support\BookingRulesRows;
use App\Modules\Scheduling\Support\BookingRulesSideEffects;
use App\Modules\Scheduling\Support\ScheduleValidation;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Зміна періоду правил запису (PATCH /booking-rules/periods/{id}, арх. 4.4, 7.4) за семантикою PATCH: передане поле
 * задається (null у правилі — «як у загальних правилах», null у date_to — безстроково), відсутнє лишається.
 *
 * - Ексклюзивний key(tenant, 'rules') (арх. 6.5), рядок FOR UPDATE; версія має збігатися з If-Match —
 *   інакше VersionConflict (412).
 * - Новий початок чи кінець — не раніше сьогодні (триваючий період можна редагувати); результат перевіряється
 *   цілком: кінець не раніше початку, хоча б одне правило, без перетину з іншими періодами.
 * - Нічого не змінилося — нічого не пишеться. Інакше version++, action_log (booking_rules_period.update),
 *   calendar_version++ і BookingRulesChanged після коміту.
 */
#[Scoped]
final readonly class UpdateBookingRulesPeriod
{
    public function __construct(
        private TenantDirectory $tenants,
        private TenantLocks $locks,
        private BookingRulesSideEffects $effects,
    ) {}

    /**
     * @throws BookingRulesPeriodNotFound
     * @throws VersionConflict
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $periodId,
        int $expectedVersion,
        BookingRulesPeriodChanges $changes,
        ActorKind $actor,
        ?string $actorId,
        ?string $userId = null,
    ): void {
        $today = ScheduleValidation::today($this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.'));
        $this->locks->rulesExclusive($db);
        $row = BookingRulesRows::lockPeriod($db, $tenantId, $periodId);

        if ((int) $row->version !== $expectedVersion) {
            throw new VersionConflict('booking rules period', $expectedVersion, (int) $row->version);
        }

        $before = BookingRulesRows::periodState($row);
        $after = $before;

        foreach (array_keys($before) as $column) {
            if ($changes->has($column)) {
                $value = $changes->attributes[$column];
                $after[$column] = in_array($column, ['date_from', 'date_to'], true)
                    ? ($value === null ? null : (string) $value)
                    : BookingRuleFields::normalize($column, $value);
            }
        }

        if ($after['date_from'] === null) {
            throw ValidationException::withMessages(['date_from' => __('validation.required', ['attribute' => __('scheduling.attributes.date_from')])]);
        }

        if ($after['date_from'] !== $before['date_from']) {
            ScheduleValidation::assertUpcoming((string) $after['date_from'], $today, 'date_from');
        }

        if ($after['date_to'] !== null && $after['date_to'] !== $before['date_to'] && $after['date_to'] < $today) {
            throw ValidationException::withMessages(['date_to' => __('scheduling.date_in_past')]);
        }

        $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        BookingRulesRows::assertPeriod($db, $tenantId, $after, $periodId);

        $update = array_intersect_key($after, array_flip($changed));

        $db->table('booking_rules')->where('tenant_id', $tenantId)->where('id', $periodId)->update([
            ...$update,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'booking_rules',
            entityId: $periodId,
            operation: 'booking_rules_period.update',
            before: array_intersect_key($before, $update),
            after: $update,
            versionAfter: $expectedVersion + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId);
    }
}

<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Support\BookingRuleFields;
use App\Modules\Scheduling\Support\BookingRulesSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Загальні правила запису — дефолтний рядок booking_rules (PUT /booking-rules, арх. 4.4, 7.4): усі поля цілком.
 *
 * - Ексклюзивний key(tenant, 'rules') (TenantLocks::rulesExclusive(), арх. 6.5): запис, що вже тримає спільний lock
 *   правил, закомітиться за старими правилами, а наступний перевірятиметься за новими — без проміжних станів.
 * - Рядка ще немає (тенант не з tenant:create) — створюється.
 * - Нічого не змінилося — нічого не пишеться. Інакше version++, action_log (booking_rules.update зі зміненими полями),
 *   calendar_version++ і BookingRulesChanged після коміту (purge сторінки запису).
 */
#[Scoped]
final readonly class UpdateBookingRules
{
    public function __construct(
        private TenantLocks $locks,
        private BookingRulesSideEffects $effects,
    ) {}

    /**
     * @param  array<string, int|bool|string|null>  $values  усі поля BookingRuleFields::all(); null лише в slot_step_minutes
     */
    public function handle(Connection $db, string $tenantId, array $values, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $after = [];

        foreach (BookingRuleFields::all() as $column) {
            if (! array_key_exists($column, $values)
                || ($values[$column] === null && ! in_array($column, BookingRuleFields::NULLABLE_IN_DEFAULT, true))) {
                throw new LogicException("The default booking rules need a value for [{$column}].");
            }

            $after[$column] = BookingRuleFields::normalize($column, $values[$column]);
        }

        $this->locks->rulesExclusive($db);

        $row = $db->table('booking_rules')->where('tenant_id', $tenantId)->whereNull('date_from')->lockForUpdate()->first();

        if ($row === null) {
            $id = (string) $db->table('booking_rules')->insertGetId([
                'tenant_id' => $tenantId,
                ...$after,
                'created_at' => $db->raw('now()'),
                'updated_at' => $db->raw('now()'),
            ]);

            ActionLog::record($db, $tenantId, $actor, $actorId, entityType: 'booking_rules', entityId: $id,
                operation: 'booking_rules.update', after: $after, versionAfter: 1, userId: $userId);
            $this->effects->changed($db, $tenantId);

            return;
        }

        $before = BookingRuleFields::values($row, BookingRuleFields::all());
        $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        $update = array_intersect_key($after, array_flip($changed));

        $db->table('booking_rules')->where('tenant_id', $tenantId)->where('id', $row->id)->update([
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
            entityId: (string) $row->id,
            operation: 'booking_rules.update',
            before: array_intersect_key($before, $update),
            after: $update,
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId);
    }
}

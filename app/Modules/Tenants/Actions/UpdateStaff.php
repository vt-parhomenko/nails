<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Data\StaffChanges;
use App\Modules\Tenants\Events\StaffChanged;
use App\Modules\Tenants\Exceptions\StaffNotFound;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Зміна майстра (PATCH /api/v1/staff/{id}, арх. 4.2, 7.4) за семантикою PATCH: ім'я, опис, колір, порядок, онлайн-запис
 * (is_bookable), активність (is_active).
 *
 * - Рядок під FOR UPDATE, версія має збігатися з If-Match — інакше VersionConflict (412).
 * - Неактивний майстер не працює: не приймає записів, не показується в майстрах і не входить у застосунок (членство без
 *   активного майстра доступу не дає, Identity\Support\ActiveMembershipResolver). Тому себе вимкнути не можна (інакше
 *   власник втратив би доступ), як і останнього активного майстра — 422 is_active.
 * - Нічого не змінилося — нічого не пишеться. Інакше version++, action_log staff.update (before/after змінених полів),
 *   calendar_version++, якщо змінилося те, що впливає на вікна (активність, онлайн-запис, порядок у «будь-якому
 *   майстрі», арх. 6.4, 6.8), і StaffChanged після коміту (purge сторінок з майстрами).
 */
final readonly class UpdateStaff
{
    private const array FIELDS = ['display_name', 'bio', 'color', 'position', 'is_bookable', 'is_active'];

    /** Поля, від яких залежать вікна й кандидати «будь-якого майстра». */
    private const array AVAILABILITY_FIELDS = ['position', 'is_bookable', 'is_active'];

    public function __construct(
        private BumpCalendarVersion $calendarVersion,
        private Dispatcher $events,
    ) {}

    /**
     * @throws StaffNotFound
     * @throws VersionConflict
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $staffId,
        int $expectedVersion,
        StaffChanges $changes,
        ActorKind $actor,
        ?string $actorStaffId,
        ?string $userId = null,
    ): void {
        $row = $db->table('staff')
            ->where('tenant_id', $tenantId)
            ->where('id', $staffId)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first() ?? throw new StaffNotFound($staffId);

        if ((int) $row->version !== $expectedVersion) {
            throw new VersionConflict('staff', $expectedVersion, (int) $row->version);
        }

        $before = [];
        $after = [];

        foreach (self::FIELDS as $field) {
            if (! $changes->has($field)) {
                continue;
            }

            $current = match ($field) {
                'position' => (int) $row->position,
                'is_bookable', 'is_active' => (bool) $row->{$field},
                default => $row->{$field},
            };

            if ($changes->attributes[$field] !== $current) {
                $before[$field] = $current;
                $after[$field] = $changes->attributes[$field];
            }
        }

        if ($after === []) {
            return;
        }

        if (($after['is_active'] ?? true) === false) {
            $this->assertCanDeactivate($db, $tenantId, $staffId, $actorStaffId);
        }

        $db->table('staff')->where('tenant_id', $tenantId)->where('id', $staffId)->update([
            ...$after,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorStaffId,
            entityType: 'staff',
            entityId: $staffId,
            operation: 'staff.update',
            before: $before,
            after: $after,
            versionAfter: $expectedVersion + 1,
            userId: $userId,
        );

        if (array_intersect(array_keys($after), self::AVAILABILITY_FIELDS) !== []) {
            $this->calendarVersion->handle($db, $tenantId);
        }

        $slug = $db->table('tenants')->where('id', $tenantId)->value('slug');

        if (! is_string($slug)) {
            throw new LogicException('The tenant row is not visible in the current transaction.');
        }

        $this->events->dispatch(new StaffChanged($tenantId, $slug, [$staffId]));
    }

    /**
     * @throws ValidationException
     */
    private function assertCanDeactivate(Connection $db, string $tenantId, string $staffId, ?string $actorStaffId): void
    {
        if ($staffId === $actorStaffId) {
            throw ValidationException::withMessages(['is_active' => __('tenants.staff_deactivate_self')]);
        }

        $othersActive = $db->table('staff')
            ->where('tenant_id', $tenantId)
            ->where('id', '<>', $staffId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $othersActive) {
            throw ValidationException::withMessages(['is_active' => __('tenants.staff_deactivate_last')]);
        }
    }
}

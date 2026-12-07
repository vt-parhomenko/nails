<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Exceptions\ScheduleExceptionNotFound;
use App\Modules\Scheduling\Support\ScheduleRows;
use App\Modules\Scheduling\Support\ScheduleSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;

/**
 * Видалення винятку розкладу (DELETE /staff/{id}/schedule/exceptions/{exception}, арх. 4.4): дні повертаються до
 * шаблону та інших винятків. Рядок видаляється фізично (на винятки ніщо не посилається), знімок лишається в
 * action_log (schedule_exception.delete) для відкату. Ексклюзивний key(tenant, staff, 'schedule') (арх. 6.5),
 * calendar_version++ і ScheduleChanged після коміту. Відкат плану агента (задача 1.5.6) передає версію, яку виняток мав
 * після створення: змінений відтоді виняток не видаляється (VersionConflict → undo_conflict).
 */
#[Scoped]
final readonly class DeleteScheduleException
{
    public function __construct(
        private ScheduleRows $rows,
        private TenantLocks $locks,
        private ScheduleSideEffects $effects,
    ) {}

    /**
     * @throws ScheduleExceptionNotFound
     * @throws VersionConflict
     */
    public function handle(Connection $db, string $tenantId, string $staffId, string $exceptionId, ActorKind $actor, ?string $actorId, ?string $userId = null, ?int $expectedVersion = null): void
    {
        $this->rows->timezoneFor($tenantId, $staffId);
        $this->locks->scheduleExclusive($db, $staffId);
        $row = ScheduleRows::lockException($db, $tenantId, $staffId, $exceptionId);

        if ($expectedVersion !== null && (int) $row->version !== $expectedVersion) {
            throw new VersionConflict('schedule exception', $expectedVersion, (int) $row->version);
        }
        $before = ScheduleRows::exceptionState(
            $row,
            ScheduleRows::intervals($db, 'schedule_exception_intervals', 'exception_id', [$exceptionId])[$exceptionId],
        );

        $db->table('schedule_exceptions')->where('tenant_id', $tenantId)->where('id', $exceptionId)->delete();

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'schedule_exception',
            entityId: $exceptionId,
            operation: 'schedule_exception.delete',
            before: $before,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, $staffId, $before['date_from'], $before['date_to']);
    }
}

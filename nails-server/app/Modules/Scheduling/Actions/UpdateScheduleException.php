<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Data\ScheduleExceptionChanges;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Exceptions\ScheduleExceptionNotFound;
use App\Modules\Scheduling\Support\ScheduleRows;
use App\Modules\Scheduling\Support\ScheduleSideEffects;
use App\Modules\Scheduling\Support\ScheduleValidation;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Зміна винятку розкладу (PATCH /staff/{id}/schedule/exceptions/{exception}, арх. 4.4) за семантикою PATCH.
 *
 * - Ексклюзивний key(tenant, staff, 'schedule') (арх. 6.5), потім рядок винятку FOR UPDATE; версія має збігатися
 *   з If-Match — інакше VersionConflict (412).
 * - Новий початок чи кінець періоду — не раніше сьогодні; результат перевіряється цілком: період і інтервали за
 *   режимом (зміна режиму без нових інтервалів перевіряє наявні). Пріоритет винятку (порядок створення) не змінюється.
 * - Нічого не змінилося — нічого не пишеться. Інакше version++, action_log (schedule_exception.update зі станом до
 *   й після), calendar_version++ і ScheduleChanged для дат старого й нового періоду.
 */
#[Scoped]
final readonly class UpdateScheduleException
{
    public function __construct(
        private ScheduleRows $rows,
        private TenantLocks $locks,
        private ScheduleSideEffects $effects,
    ) {}

    /**
     * @throws ScheduleExceptionNotFound
     * @throws VersionConflict
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $staffId,
        string $exceptionId,
        int $expectedVersion,
        ScheduleExceptionChanges $changes,
        ActorKind $actor,
        ?string $actorId,
        ?string $userId = null,
    ): void {
        $today = ScheduleValidation::today($this->rows->timezoneFor($tenantId, $staffId));
        $this->locks->scheduleExclusive($db, $staffId);
        $row = ScheduleRows::lockException($db, $tenantId, $staffId, $exceptionId);

        if ((int) $row->version !== $expectedVersion) {
            throw new VersionConflict('schedule exception', $expectedVersion, (int) $row->version);
        }

        $intervals = ScheduleRows::intervals($db, 'schedule_exception_intervals', 'exception_id', [$exceptionId])[$exceptionId];
        $before = ScheduleRows::exceptionState($row, $intervals);

        $dateFrom = $changes->dateFrom ?? $before['date_from'];
        $dateTo = $changes->dateTo ?? $before['date_to'];
        $mode = $changes->mode ?? ExceptionMode::from($before['mode']);
        $newIntervals = $changes->intervals ?? $intervals;

        if ($dateFrom !== $before['date_from']) {
            ScheduleValidation::assertUpcoming($dateFrom, $today, 'date_from');
        }

        if ($dateTo !== $before['date_to']) {
            ScheduleValidation::assertUpcoming($dateTo, $today, 'date_to');
        }

        ScheduleValidation::assertExceptionPeriod($dateFrom, $dateTo);
        ScheduleValidation::assertException($mode, $newIntervals);

        $after = [
            ...$before,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'mode' => $mode->value,
            'note' => $changes->clearNote ? null : ($changes->note ?? $before['note']),
            'intervals' => ScheduleRows::intervalsState($newIntervals),
        ];
        $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        $db->table('schedule_exceptions')->where('tenant_id', $tenantId)->where('id', $exceptionId)->update([
            'date_from' => $after['date_from'],
            'date_to' => $after['date_to'],
            'mode' => $after['mode'],
            'note' => $after['note'],
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        if (in_array('intervals', $changed, true)) {
            $db->table('schedule_exception_intervals')->where('tenant_id', $tenantId)->where('exception_id', $exceptionId)->delete();
            ScheduleRows::insertIntervals($db, 'schedule_exception_intervals', 'exception_id', $tenantId, $exceptionId, $newIntervals);
        }

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'schedule_exception',
            entityId: $exceptionId,
            operation: 'schedule_exception.update',
            before: array_intersect_key($before, array_flip($changed)),
            after: array_intersect_key($after, array_flip($changed)),
            versionAfter: $expectedVersion + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, $staffId, min($before['date_from'], $dateFrom), max($before['date_to'], $dateTo));
    }
}

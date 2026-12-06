<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Data\NewScheduleException;
use App\Modules\Scheduling\Support\ScheduleRows;
use App\Modules\Scheduling\Support\ScheduleSideEffects;
use App\Modules\Scheduling\Support\ScheduleValidation;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Новий виняток розкладу майстра (POST /staff/{id}/schedule/exceptions; пункти плану агента set_schedule_override,
 * set_day_off, block_time, арх. 4.4). Один пункт плану — одна дата: «наступного тижня працюю пн, ср, чт…» — це
 * окремий виняток на кожну увімкнену дату, а вимкнений день винятку не отримує й лишається за шаблоном.
 *
 * - Період — від сьогодні (минуле не переписуємо), щонайбільше 366 дат; інтервали — за правилами режиму
 *   (ScheduleValidation). Пізніший виняток на ту саму дату має пріоритет (арх. 6.2).
 * - Ексклюзивний key(tenant, staff, 'schedule') (TenantLocks, арх. 6.5): виняток чекає, доки паралельний запис на
 *   цього майстра, що вже тримає спільний lock, закомітиться, і навпаки — тож записати клієнта в щойно закритий
 *   день мовчки не вийде.
 * - action_log (schedule_exception.create), calendar_version++ і ScheduleChanged після коміту.
 */
#[Scoped]
final readonly class CreateScheduleException
{
    public function __construct(
        private ScheduleRows $rows,
        private TenantLocks $locks,
        private ScheduleSideEffects $effects,
    ) {}

    /**
     * @return string id винятку
     *
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $staffId,
        NewScheduleException $exception,
        ActorKind $actor,
        ?string $actorId,
        ?string $userId = null,
    ): string {
        $today = ScheduleValidation::today($this->rows->timezoneFor($tenantId, $staffId));

        ScheduleValidation::assertUpcoming($exception->dateFrom, $today, 'date_from');
        ScheduleValidation::assertExceptionPeriod($exception->dateFrom, $exception->dateTo);
        ScheduleValidation::assertException($exception->mode, $exception->intervals);

        $this->locks->scheduleExclusive($db, $staffId);

        // id — uuidv7() у БД: у межах сесії монотонний, тож порядок винятків, створених в одній транзакції (план
        // агента), зберігається навіть за однакового created_at.
        $id = (string) $db->table('schedule_exceptions')->insertGetId([
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'date_from' => $exception->dateFrom,
            'date_to' => $exception->dateTo,
            'mode' => $exception->mode->value,
            'note' => $exception->note,
            'source' => $exception->source->value,
            'created_by_type' => $actor->value,
            'created_by_user_id' => $userId,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);
        ScheduleRows::insertIntervals($db, 'schedule_exception_intervals', 'exception_id', $tenantId, $id, $exception->intervals);

        $row = ScheduleRows::lockException($db, $tenantId, $staffId, $id);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'schedule_exception',
            entityId: $id,
            operation: 'schedule_exception.create',
            after: ScheduleRows::exceptionState($row, $exception->intervals),
            versionAfter: 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, $staffId, $exception->dateFrom, $exception->dateTo);

        return $id;
    }
}

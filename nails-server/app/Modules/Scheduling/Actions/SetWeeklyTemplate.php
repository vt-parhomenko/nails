<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Support\ScheduleRows;
use App\Modules\Scheduling\Support\ScheduleSideEffects;
use App\Modules\Scheduling\Support\ScheduleValidation;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Тижневий шаблон майстра з дати (PUT /staff/{id}/schedule/templates; пункт плану агента set_weekly_template,
 * арх. 4.4): нова версія діє з valid_from безстроково.
 *
 * - valid_from — не раніше сьогодні (минуле не переписуємо); без дати — сьогодні тенанта.
 * - Версія, що діє на valid_from і почалася раніше, закривається днем перед ним (valid_to); версії, що починаються
 *   з valid_from чи пізніше, замінюються новою. Минулі версії лишаються історією. EXCLUDE у БД — запобіжник.
 * - Ексклюзивний key(tenant, staff, 'schedule') (TenantLocks, арх. 6.5): серіалізується з повторною перевіркою
 *   запису під спільним lock.
 * - Нічого не змінюється (та сама безстрокова версія з тими самими інтервалами) — нічого не пишеться.
 * - Інакше action_log (schedule_template.set: замінені версії й нова), calendar_version++ і ScheduleChanged.
 */
#[Scoped]
final readonly class SetWeeklyTemplate
{
    public function __construct(
        private ScheduleRows $rows,
        private TenantLocks $locks,
        private ScheduleSideEffects $effects,
    ) {}

    /**
     * @param  list<ScheduleInterval>  $intervals  день тижня в кожного обов'язковий
     * @return string id чинної з valid_from версії
     *
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $staffId,
        ?string $validFrom,
        array $intervals,
        ActorKind $actor,
        ?string $actorId,
        ?string $userId = null,
    ): string {
        $today = ScheduleValidation::today($this->rows->timezoneFor($tenantId, $staffId));
        $validFrom ??= $today;

        ScheduleValidation::assertUpcoming($validFrom, $today, 'valid_from');
        ScheduleValidation::assertTemplate($intervals);

        $this->locks->scheduleExclusive($db, $staffId);

        $affected = $db->table('schedule_templates')
            ->where('tenant_id', $tenantId)
            ->where('staff_id', $staffId)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $validFrom))
            ->orderBy('valid_from')
            ->lockForUpdate()
            ->get()
            ->all();

        $affectedIntervals = ScheduleRows::intervals($db, 'schedule_template_intervals', 'template_id', array_values(array_map(
            static fn (object $row): string => (string) $row->id,
            $affected,
        )));
        $after = ScheduleRows::intervalsState($intervals);

        if (count($affected) === 1 && $affected[0]->valid_to === null && (string) $affected[0]->valid_from <= $validFrom
            && ScheduleRows::intervalsState($affectedIntervals[(string) $affected[0]->id]) === $after) {
            return (string) $affected[0]->id;
        }

        $before = [];

        foreach ($affected as $row) {
            $before[] = [
                'id' => (string) $row->id,
                'valid_from' => substr((string) $row->valid_from, 0, 10),
                'valid_to' => $row->valid_to === null ? null : substr((string) $row->valid_to, 0, 10),
                'intervals' => ScheduleRows::intervalsState($affectedIntervals[(string) $row->id]),
            ];

            if ((string) $row->valid_from >= $validFrom) {
                $db->table('schedule_templates')->where('tenant_id', $tenantId)->where('id', $row->id)->delete();
            } else {
                $db->table('schedule_templates')->where('tenant_id', $tenantId)->where('id', $row->id)->update([
                    'valid_to' => CarbonImmutable::parse($validFrom)->subDay()->toDateString(),
                    'updated_at' => $db->raw('now()'),
                ]);
            }
        }

        $templateId = (string) $db->table('schedule_templates')->insertGetId([
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'valid_from' => $validFrom,
            'valid_to' => null,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);
        ScheduleRows::insertIntervals($db, 'schedule_template_intervals', 'template_id', $tenantId, $templateId, $intervals);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'staff',
            entityId: $staffId,
            operation: 'schedule_template.set',
            before: ['versions' => $before],
            after: ['id' => $templateId, 'valid_from' => $validFrom, 'valid_to' => null, 'intervals' => $after],
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, $staffId, $validFrom, null);

        return $templateId;
    }
}

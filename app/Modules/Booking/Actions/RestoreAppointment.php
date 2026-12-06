<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Enums\RestoreRejection;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\RestoreRejected;
use App\Modules\Booking\Support\AppointmentRows;
use App\Modules\Booking\Support\AppointmentSideEffects;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use LogicException;
use stdClass;

/**
 * Повернути скасований запис у попередній статус (арх. 4.6, 8.5.6) — єдиний дозволений шлях із cancelled, лише для
 * відкату плану агента (origin = undo, PlanExecutor — 1.5.6; HTTP-маршруту немає).
 *
 * «Actor undo» тут — це обов'язкове посилання на рядок action_log самого скасування ($cancelLogId): лише план відкату
 * знає, яку дію він повертає. Умови:
 * - рядок — appointment.cancel саме цього запису (інакше NotACancellation);
 * - скасування було не пізніше RESTORE_WINDOW_HOURS год тому (Expired);
 * - запис досі скасований і після скасування не змінювався: version = version_after рядка (Changed);
 * - попередній статус (pending чи confirmed) — з before рядка; вільність часу перевіряє сам EXCLUDE, бо статус
 *   повертається в його предикат: 23P01 — SlotTaken.
 * Поля скасування очищаються, version++, подія restored, action_log appointment.restore (undoes_log_id — в after,
 * доки колонки немає, арх. 4.12), calendar_version++. Нагадування знову стане в outbox з етапу 2 (арх. 9.2).
 */
#[Scoped]
final readonly class RestoreAppointment
{
    /** Скільки годин після скасування його можна відкотити (арх. 8.5.6). */
    public const int RESTORE_WINDOW_HOURS = 24;

    public function __construct(
        private AppointmentRows $rows,
        private TenantDirectory $tenants,
        private AppointmentSideEffects $effects,
    ) {}

    /**
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws RestoreRejected
     */
    public function handle(Connection $db, string $tenantId, string $appointmentId, string $cancelLogId, AppointmentActor $actor): AppointmentStatus
    {
        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $log = $db->selectOne(<<<'SQL'
            select before->>'status' as previous_status, version_after, extract(epoch from occurred_at)::bigint as occurred_epoch
              from action_log
             where tenant_id = ? and id = ? and entity_type = 'appointment' and entity_id = ? and operation = 'appointment.cancel'
            SQL, [$tenantId, $cancelLogId, $appointmentId]);

        $previous = $log instanceof stdClass ? AppointmentStatus::tryFrom((string) $log->previous_status) : null;

        if (! $log instanceof stdClass || $previous === null || ! $previous->occupiesSlot()) {
            throw new RestoreRejected(RestoreRejection::NotACancellation);
        }

        if ((int) $log->occurred_epoch < CarbonImmutable::now()->subHours(self::RESTORE_WINDOW_HOURS)->getTimestamp()) {
            throw new RestoreRejected(RestoreRejection::Expired);
        }

        $row = $this->rows->lock($db, $tenantId, $appointmentId, $timezone);

        if ($row->status !== AppointmentStatus::Cancelled || $row->version !== (int) $log->version_after) {
            throw new RestoreRejected(RestoreRejection::Changed);
        }

        $db->statement('savepoint restore_appointment');

        try {
            $db->table('appointments')->where('tenant_id', $tenantId)->where('id', $appointmentId)->update([
                'status' => $previous->value,
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancel_reason' => null,
                'version' => $db->raw('version + 1'),
                'updated_at' => $db->raw('now()'),
            ]);
            $db->statement('release savepoint restore_appointment');
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '23P01') {
                throw $e;
            }

            $db->statement('rollback to savepoint restore_appointment');

            throw new RestoreRejected(RestoreRejection::SlotTaken);
        }

        $this->effects->changed(
            $db,
            $tenantId,
            $appointmentId,
            AppointmentEventType::Restored,
            'appointment.restore',
            $actor,
            ['from' => AppointmentStatus::Cancelled->value, 'to' => $previous->value, 'undoes_log_id' => $cancelLogId],
            before: ['status' => AppointmentStatus::Cancelled->value, 'cancelled_by' => $row->cancelledBy, 'cancel_reason' => $row->cancelReason],
            after: ['status' => $previous->value, 'cancelled_by' => null, 'cancel_reason' => null, 'undoes_log_id' => $cancelLogId],
            versionAfter: $row->version + 1,
            staffIds: [$row->staffId],
            dates: [$row->localDate($timezone)],
        );

        return $previous;
    }
}

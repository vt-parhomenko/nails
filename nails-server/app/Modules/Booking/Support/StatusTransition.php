<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Support\VersionConflict;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Зміна статусу запису (арх. 4.6): спільний крок ConfirmAppointment, DeclineAppointment, CancelAppointment,
 * CompleteAppointment, MarkAppointmentNoShow і автозавершення.
 *
 * 1. Lock-и запису й рядок FOR UPDATE (AppointmentRows::lock).
 * 2. Версія, якщо її передано (If-Match, план агента), має збігатися — інакше VersionConflict (412 / plan_stale).
 * 3. Перехід має бути дозволеним (AppointmentStatus::canBecome): інакше InvalidStatusTransition (422) — зокрема повтор
 *    тієї самої дії й будь-який шлях із cancelled (повернення — лише RestoreAppointment). Далі — передумова дії.
 * 4. UPDATE статусу й полів дії, version++; appointment_events, action_log (стан до й після), calendar_version++ і
 *    AppointmentChanged — AppointmentSideEffects.
 */
#[Scoped]
final readonly class StatusTransition
{
    public function __construct(
        private AppointmentRows $rows,
        private TenantDirectory $tenants,
        private AppointmentSideEffects $effects,
    ) {}

    /**
     * @param  array<string, mixed>  $columns  інші колонки запису, які змінює дія (значення або raw-вираз)
     * @param  array<string, mixed>  $after  стан після зміни, крім статусу (для action_log)
     * @param  array<string, mixed>  $eventData  дані події історії, крім статусів
     * @param  (Closure(AppointmentRow): array{columns?: array<string, mixed>, before?: array<string, mixed>, after?: array<string, mixed>, event?: array<string, mixed>})|null  $prepare
     *
     * $prepare — передумова дії й зміни, що залежать від заблокованого рядка (кидає InvalidStatusTransition).
     *
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws InvalidStatusTransition
     * @throws VersionConflict
     */
    public function apply(
        Connection $db,
        string $tenantId,
        string $appointmentId,
        AppointmentStatus $to,
        AppointmentEventType $event,
        string $operation,
        AppointmentActor $actor,
        ?int $expectedVersion,
        array $columns = [],
        array $after = [],
        array $eventData = [],
        ?Closure $prepare = null,
    ): AppointmentRow {
        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $row = $this->rows->lock($db, $tenantId, $appointmentId, $timezone);

        if ($expectedVersion !== null && $row->version !== $expectedVersion) {
            throw new VersionConflict('appointment', $expectedVersion, $row->version);
        }

        if (! $row->status->canBecome($to)) {
            throw new InvalidStatusTransition($row->status);
        }

        $prepared = $prepare === null ? [] : $prepare($row);
        $columns = [...$columns, ...$prepared['columns'] ?? []];
        $before = $prepared['before'] ?? [];
        $after = [...$after, ...$prepared['after'] ?? []];
        $eventData = [...$eventData, ...$prepared['event'] ?? []];

        $db->table('appointments')->where('tenant_id', $tenantId)->where('id', $appointmentId)->update([
            ...$columns,
            'status' => $to->value,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        $this->effects->changed(
            $db,
            $tenantId,
            $appointmentId,
            $event,
            $operation,
            $actor,
            ['from' => $row->status->value, 'to' => $to->value, ...$eventData],
            before: ['status' => $row->status->value, ...$before],
            after: ['status' => $to->value, ...$after],
            versionAfter: $row->version + 1,
            staffIds: [$row->staffId],
            dates: [$row->localDate($timezone)],
        );

        return $row;
    }
}

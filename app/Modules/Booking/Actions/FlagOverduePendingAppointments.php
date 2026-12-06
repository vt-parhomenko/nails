<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Events\AppointmentPendingOverdue;
use App\Modules\Booking\Support\AppointmentRows;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Нагадування майстру про записи, що понад OVERDUE_AFTER_HOURS год чекають рішення (pending, арх. 9.3, 9.5): один раз
 * на запис і без автовідхилення. Пише в історію запису подію pending_overdue (вона ж — позначка «вже нагадали» для
 * pending_appointments_overdue()) і подію AppointmentPendingOverdue після коміту — push майстру з 1.4.6.
 *
 * Рядок запису блокується (FOR UPDATE), тож дві паралельні задачі не нагадають двічі. Запис, який тим часом
 * підтвердили чи відхилили, пропускається. Сам запис не змінюється: ні version, ні calendar_version, ні action_log.
 */
final readonly class FlagOverduePendingAppointments
{
    /** Скільки годин запис може чекати рішення до нагадування (арх. 9.5). */
    public const int OVERDUE_AFTER_HOURS = 2;

    public function __construct(private Dispatcher $events) {}

    /**
     * @param  list<string>  $appointmentIds
     * @return int скільки нагадувань поставлено
     */
    public function handle(Connection $db, string $tenantId, array $appointmentIds, CarbonImmutable $now): int
    {
        $flagged = 0;
        $createdBefore = AppointmentRows::moment($now->subHours(self::OVERDUE_AFTER_HOURS));

        foreach ($appointmentIds as $appointmentId) {
            $row = $db->table('appointments')
                ->where('tenant_id', $tenantId)
                ->where('id', $appointmentId)
                ->where('status', AppointmentStatus::Pending->value)
                ->where('created_at', '<=', $createdBefore)
                ->lockForUpdate()
                ->first(['id', 'staff_id']);

            $alreadyFlagged = $row === null || $db->table('appointment_events')
                ->where('tenant_id', $tenantId)
                ->where('appointment_id', $appointmentId)
                ->where('event', AppointmentEventType::PendingOverdue->value)
                ->exists();

            if ($alreadyFlagged) {
                continue;
            }

            $db->table('appointment_events')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenantId,
                'appointment_id' => $appointmentId,
                'event' => AppointmentEventType::PendingOverdue->value,
                'actor_type' => ActorKind::System->value,
                'actor_id' => null,
                'data' => '{}',
                'created_at' => $db->raw('now()'),
            ]);

            $this->events->dispatch(new AppointmentPendingOverdue($tenantId, $appointmentId, (string) $row->staff_id));
            $flagged++;
        }

        return $flagged;
    }
}

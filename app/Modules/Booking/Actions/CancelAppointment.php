<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Support\AppointmentRow;
use App\Modules\Booking\Support\StatusTransition;
use App\Platform\Support\VersionConflict;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;

/**
 * Скасувати запис: pending | confirmed → cancelled (арх. 4.6) — майстром, агентом чи клієнтом. cancelled_at, cancelled_by
 * (актор), cancel_reason. Слот звільняється.
 *
 * Клієнт (сторінка /b/{code}, Mini App, клієнтський агент) може скасувати запис будь-коли до його початку, без
 * мінімального терміну (ТЗ: «завжди, без обмежень у часі»); запис, що вже почався, — лише майстер (припущення [П]
 * задачі 1.3.3, арх. 17): інакше скасування після візиту зникло б зі статистики й автозавершення.
 *
 * Рядок action_log цієї дії (before.status — попередній статус, version_after) — підстава для RestoreAppointment у
 * плані відкату (арх. 8.5.6), тож Action повертає його id. «Повідомити клієнта» — у даних події; повідомлення — з
 * outbox етапу 2 (арх. 9.2).
 */
#[Scoped]
final readonly class CancelAppointment
{
    public function __construct(private StatusTransition $transition) {}

    /**
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws InvalidStatusTransition
     * @throws VersionConflict
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $appointmentId,
        AppointmentActor $actor,
        CancelReason $reason = CancelReason::Other,
        ?int $expectedVersion = null,
        bool $notifyClient = false,
    ): void {
        $this->transition->apply($db, $tenantId, $appointmentId, AppointmentStatus::Cancelled, AppointmentEventType::Cancelled,
            'appointment.cancel', $actor, $expectedVersion,
            columns: [
                'cancelled_at' => $db->raw('now()'),
                'cancelled_by' => $actor->kind->value,
                'cancel_reason' => $reason->value,
            ],
            after: ['cancelled_by' => $actor->kind->value, 'cancel_reason' => $reason->value, 'notify_client' => $notifyClient],
            eventData: ['reason' => $reason->value, 'notify_client' => $notifyClient],
            prepare: $actor->kind->isClient() ? self::beforeStart(CarbonImmutable::now()) : null,
        );
    }

    /**
     * Передумова для клієнта: запис ще не почався.
     *
     * @return Closure(AppointmentRow): array{}
     */
    private static function beforeStart(CarbonImmutable $now): Closure
    {
        return static function (AppointmentRow $row) use ($now): array {
            if (! $row->startsAt->greaterThan($now)) {
                throw new InvalidStatusTransition($row->status, 'appointments.client_change_after_start');
            }

            return [];
        };
    }
}

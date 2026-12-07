<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Support\StatusTransition;
use App\Platform\Support\VersionConflict;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;

/**
 * Підтвердити запис, що чекає рішення майстра: pending → confirmed (арх. 4.6), confirmed_at = зараз. Слот запис уже
 * займав, тож вікна не змінюються. «Повідомити клієнта» — у даних події; повідомлення — з outbox етапу 2 (арх. 9.2).
 */
#[Scoped]
final readonly class ConfirmAppointment
{
    public function __construct(private StatusTransition $transition) {}

    /**
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws InvalidStatusTransition
     * @throws VersionConflict
     */
    public function handle(Connection $db, string $tenantId, string $appointmentId, AppointmentActor $actor, ?int $expectedVersion = null, bool $notifyClient = false): void
    {
        $this->transition->apply($db, $tenantId, $appointmentId, AppointmentStatus::Confirmed, AppointmentEventType::Confirmed,
            'appointment.confirm', $actor, $expectedVersion,
            columns: ['confirmed_at' => $db->raw('now()')],
            after: ['notify_client' => $notifyClient],
            eventData: ['notify_client' => $notifyClient],
        );
    }
}

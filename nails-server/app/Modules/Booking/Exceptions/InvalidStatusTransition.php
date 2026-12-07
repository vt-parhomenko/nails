<?php

namespace App\Modules\Booking\Exceptions;

use App\Modules\Booking\Enums\AppointmentStatus;
use RuntimeException;

/**
 * Дію не можна виконати із записом у поточному статусі (арх. 4.6): недозволений перехід, повтор тієї самої дії
 * (підтвердити підтверджений), будь-який шлях із cancelled, крім RestoreAppointment, або передумова дії (виконати чи
 * «не прийшов» — лише після початку запису). HTTP-шар відповідає 422 invalid_status_transition.
 */
final class InvalidStatusTransition extends RuntimeException
{
    /**
     * @param  string  $reason  ключ локалізації тексту для людини (appointments.*)
     */
    public function __construct(public readonly AppointmentStatus $current, public readonly string $reason = 'appointments.transition_not_allowed')
    {
        parent::__construct("The appointment in status [{$current->value}] cannot be changed this way.");
    }
}

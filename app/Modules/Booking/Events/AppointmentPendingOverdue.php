<?php

namespace App\Modules\Booking\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Запис понад 2 год чекає рішення майстра (pending, арх. 9.3 appointment.pending_overdue, 9.5): один раз на запис,
 * без автовідхилення. Після коміту; push майстру підключає задача 1.4.6 (FCM), до того подію ніхто не слухає, а
 * в історії запису лишається pending_overdue.
 */
final readonly class AppointmentPendingOverdue implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $appointmentId,
        public string $staffId,
    ) {}
}

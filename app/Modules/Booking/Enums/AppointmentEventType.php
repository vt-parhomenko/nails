<?php

namespace App\Modules\Booking\Enums;

/**
 * Подія історії запису (appointment_events.event, арх. 4.6) і вид зміни в доменній події AppointmentChanged.
 * Перелік відкритий (нагадування reminder_* додасть етап 2), тож CHECK-обмеження в колонки немає.
 */
enum AppointmentEventType: string
{
    case Created = 'created';

    case Confirmed = 'confirmed';

    case Declined = 'declined';

    case Cancelled = 'cancelled';

    case Completed = 'completed';

    case NoShow = 'no_show';

    case Rescheduled = 'rescheduled';

    case Restored = 'restored';

    /** Змінено нотатку майстра чи фактичну суму (PATCH /appointments/{id}). */
    case Updated = 'updated';

    /** Майстру нагадали про запис, що понад 2 год чекає рішення (арх. 9.5); один раз на запис. */
    case PendingOverdue = 'pending_overdue';
}

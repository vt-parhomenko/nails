<?php

namespace App\Modules\Booking\Enums;

/**
 * Чому скасований запис не можна повернути (RestoreAppointment, арх. 4.6, 8.5.6). Для плану відкату (1.5.6) усе це —
 * undo_conflict з поясненням.
 */
enum RestoreRejection: string
{
    /** Указаний рядок журналу — не скасування цього запису. */
    case NotACancellation = 'not_a_cancellation';

    /** Від скасування минуло понад 24 год. */
    case Expired = 'expired';

    /** Запис уже не скасований або після скасування змінювався (version). */
    case Changed = 'changed';

    /** Час уже зайнято іншим записом (EXCLUDE). */
    case SlotTaken = 'slot_taken';
}

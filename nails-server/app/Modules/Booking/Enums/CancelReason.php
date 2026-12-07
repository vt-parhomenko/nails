<?php

namespace App\Modules\Booking\Enums;

/**
 * Причина скасування запису (appointments.cancel_reason, арх. 4.6, 8.5.3 propose_cancel). undo — скасування як
 * зворотна дія плану відкату (арх. 8.5.6); з API майстра її не передати.
 */
enum CancelReason: string
{
    /** Клієнт попросив скасувати (або скасував сам за посиланням). */
    case ClientCancelled = 'client_cancelled';

    /** Майстер не може (захворів, змінилися плани). */
    case MasterUnavailable = 'master_unavailable';

    case Other = 'other';

    /** Відкат запису, створеного планом агента (арх. 8.5.6). */
    case Undo = 'undo';
}

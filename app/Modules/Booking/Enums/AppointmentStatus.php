<?php

namespace App\Modules\Booking\Enums;

/**
 * Статус запису (арх. 4.6). Слот займають pending і confirmed (EXCLUDE appointments_no_overlap).
 */
enum AppointmentStatus: string
{
    case Pending = 'pending';

    case Confirmed = 'confirmed';

    case Completed = 'completed';

    case Cancelled = 'cancelled';

    case Declined = 'declined';

    case NoShow = 'no_show';

    /** Чи займає запис час майстра. */
    public function occupiesSlot(): bool
    {
        return $this === self::Pending || $this === self::Confirmed;
    }
}

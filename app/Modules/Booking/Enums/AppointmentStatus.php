<?php

namespace App\Modules\Booking\Enums;

/**
 * Статус запису (арх. 4.6). Слот займають pending і confirmed (EXCLUDE appointments_no_overlap).
 *
 * Переходи (canBecome): pending → confirmed | declined | cancelled; confirmed → completed | no_show | cancelled.
 * Повернення cancelled → попередній статус — не перехід, а відкат: лише RestoreAppointment (арх. 4.6, 8.5.6).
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

    /** Чи дозволено перейти з цього статусу в $to (арх. 4.6); той самий статус — теж ні. */
    public function canBecome(self $to): bool
    {
        return match ($this) {
            self::Pending => in_array($to, [self::Confirmed, self::Declined, self::Cancelled], true),
            self::Confirmed => in_array($to, [self::Completed, self::NoShow, self::Cancelled], true),
            self::Completed, self::Cancelled, self::Declined, self::NoShow => false,
        };
    }
}

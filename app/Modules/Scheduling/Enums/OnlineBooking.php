<?php

namespace App\Modules\Scheduling\Enums;

/**
 * Чи може клієнт зараз записатися онлайн до майстра на еталонну послугу сітки слотів дня (задача 1.4.13, арх. 7.24).
 * Порядок випадків — пріоритет: показується перша причина, що діє. Усе, крім Enabled, робить кожен майбутній
 * вільний слот «ще не відкритим» з причиною NotOfferedReason::OnlineBookingOff.
 */
enum OnlineBooking: string
{
    /** Сторінка запису пропонує цього майстра й цю послугу. */
    case Enabled = 'enabled';

    /** Сторінка запису тенанта недоступна: немає правил запису чи опублікованого тексту згоди (як BookingPage::isBookable()). */
    case BookingPageUnavailable = 'booking_page_unavailable';

    /** Онлайн-запис майстра вимкнено (staff.is_bookable = false) або майстер не працює в студії (is_active = false). */
    case StaffDisabled = 'staff_disabled';

    /** На послугу (чи одну з обраних додаткових) не можна записатися онлайн (is_bookable_online = false). */
    case ServiceNotOnline = 'service_not_online';
}

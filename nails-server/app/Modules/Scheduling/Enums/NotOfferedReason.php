<?php

namespace App\Modules\Scheduling\Enums;

/**
 * Чому вільне вікно майстра зараз не пропонується клієнтам (сітка слотів дня, задача 1.4.13, арх. 7.24).
 *
 * Перші чотири причини ставить рушій вікон (AvailabilityEngine, аудиторія STAFF) — той самий крок, на якому вікно
 * відпало б для клієнта (арх. 6.2): минуле й мінімальний час (фільтр t ≥ now + min_lead), горизонт дати, ущільнення.
 * OnlineBookingOff — сітка (StaffCalendarSlots): вибір чи майстер недоступні клієнтам (BookingTargets) або сторінка
 * запису тенанта недоступна. Порядок випадків — пріоритет: показується перша причина, що діє.
 */
enum NotOfferedReason: string
{
    /** Початок уже минув. */
    case Past = 'past';

    /** Онлайн-запис вимкнено: майстру, для послуги чи всієї сторінки запису тенанта (OnlineBooking). */
    case OnlineBookingOff = 'online_booking_off';

    /** Дата за горизонтом запису (horizon_days правил дати). */
    case BeyondHorizon = 'beyond_horizon';

    /** До початку менше мінімального часу до запису (min_lead_minutes правил дати). */
    case MinLead = 'min_lead';

    /** Притримано ущільненням: клієнт бачить лише N вікон, найближчих до наявних записів (compaction_slots). */
    case Compaction = 'compaction';
}

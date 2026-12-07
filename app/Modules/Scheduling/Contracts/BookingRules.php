<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\Data\BookingWindow;
use App\Modules\Scheduling\Data\EffectiveBookingRules;
use App\Modules\Scheduling\Enums\ConfirmationMode;

/**
 * Правила запису для інших модулів (арх. 4.4, 6.1). Викликається в транзакції тенанта.
 */
interface BookingRules
{
    /**
     * Як підтверджується запис на локальну дату тенанта (Y-m-d): auto → confirmed, manual → pending (арх. 6.5, крок 7).
     * За ефективними правилами дати — дефолт із періодом (задача 1.2.3); без правил — manual, тобто рішення за майстром.
     */
    public function confirmationMode(string $date): ConfirmationMode;

    /**
     * Мінімальний час до запису, горизонт і «будь-який вільний майстер» для клієнтів (bootstrap сторінки запису,
     * задачі 1.1.7, 1.3.2) — із загальних (дефолтних) правил: HTML кешується, а дата клієнта невідома. Періоди діють
     * у самих вікнах (рушій бере правила кожної дати). null — правил немає, тобто клієнтам записатися не можна.
     */
    public function clientWindow(): ?BookingWindow;

    /**
     * Правила, що діють на локальну дату тенанта (Y-m-d): дефолт із полями періоду, що її містить (задача 1.2.3), —
     * для інструмента агента get_booking_rules (лише читання, арх. 8.5.3). null — правил ще немає.
     */
    public function forDate(string $date): ?EffectiveBookingRules;
}

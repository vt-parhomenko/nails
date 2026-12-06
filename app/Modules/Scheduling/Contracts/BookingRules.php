<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\Data\BookingWindow;
use App\Modules\Scheduling\Enums\ConfirmationMode;

/**
 * Правила запису для інших модулів (арх. 4.4, 6.1). Викликається в транзакції тенанта.
 */
interface BookingRules
{
    /**
     * Як підтверджується запис на локальну дату тенанта (Y-m-d): auto → confirmed, manual → pending (арх. 6.5, крок 7).
     * v0 — з дефолтного рядка правил (періоди — задача 1.2.3); без правил — manual, тобто рішення за майстром.
     */
    public function confirmationMode(string $date): ConfirmationMode;

    /**
     * Мінімальний час до запису й горизонт для клієнтів (сторінка запису, задача 1.1.7). v0 — з дефолтного рядка
     * правил, як і рушій вікон (арх. 6.7); null — правил немає, тобто клієнтам записатися не можна.
     */
    public function clientWindow(): ?BookingWindow;
}

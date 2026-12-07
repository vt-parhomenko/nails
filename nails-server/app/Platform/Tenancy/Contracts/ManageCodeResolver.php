<?php

namespace App\Platform\Tenancy\Contracts;

use App\Platform\Tenancy\ResolvedManageCode;

/**
 * Пошук запису за кодом посилання керування /b/{code} (арх. 5.3, 5.5, 11.5; задача 1.3.3): у шляху немає slug, тож
 * тенанта визначає сам код.
 *
 * Реалізація (Booking\Support\DatabaseManageCodeResolver) викликає SECURITY DEFINER-функцію appointment_by_manage_code()
 * поза транзакцією тенанта. Без модуля Booking діє закрита заглушка NoManageCodes.
 */
interface ManageCodeResolver
{
    /**
     * Тенант і запис або null (404): код не того формату, невідомий, прострочений (кінець візиту + 7 днів) чи тенант
     * не активний.
     */
    public function resolve(string $code): ?ResolvedManageCode;
}

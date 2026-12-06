<?php

namespace App\Modules\Booking\Contracts;

use Illuminate\Database\Query\Builder;

/**
 * Записи клієнтів для модуля Clients (арх. 3.2, правило 2; 5.6). Викликається в транзакції тенанта.
 */
interface ClientAppointments
{
    /**
     * Підзапит `select client_id` записів цього майстра в будь-якому статусі (минулих і майбутніх) — для видимості
     * клієнтів майстру студії (скоуп VisibleToActor): клієнт видимий, якщо в нього є запис до майстра.
     */
    public function clientIdsOfStaff(string $staffId): Builder;
}

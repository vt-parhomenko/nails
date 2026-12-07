<?php

namespace App\Modules\Booking\Contracts;

use Carbon\CarbonImmutable;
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

    /**
     * Підзапит `select client_id, distance` для словника розпізнавання мовлення (арх. 8.3, задача 1.5.3): клієнти, у
     * яких є запис (будь-який статус) від $since — зокрема майбутній; distance — секунди від $now до найближчого з цих
     * записів (у минулому чи майбутньому), щоб першими йшли клієнти, про яких майстер говорить зараз.
     */
    public function recentClientActivity(CarbonImmutable $now, CarbonImmutable $since): Builder;
}

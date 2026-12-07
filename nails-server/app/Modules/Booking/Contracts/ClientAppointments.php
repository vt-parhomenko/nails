<?php

namespace App\Modules\Booking\Contracts;

use App\Modules\Booking\Data\ClientVisitDigest;
use App\Modules\Identity\Data\Member;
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

    /**
     * Підзапит `select client_id` записів із будь-якою з цих послуг (основна, комбо чи додаткова позиція) у будь-якому
     * статусі, крім скасованих і відхилених, — фільтр «та, що з педикюром» (service_hint) пошуку клієнтів агентом
     * (ClientMatcher, задача 1.5.5, арх. 8.5.5).
     *
     * @param  list<string>  $serviceIds
     */
    public function clientIdsWithServices(array $serviceIds): Builder;

    /**
     * Останній виконаний візит (з послугами) і найближчий майбутній запис кожного з клієнтів серед записів, які бачить
     * учасник (VisibleToActor), — для кандидатів find_clients агента (задача 1.5.5, арх. 8.5.3). Клієнт без жодного —
     * усе null.
     *
     * @param  list<string>  $clientIds
     * @return array<string, ClientVisitDigest> за id клієнта
     */
    public function visitDigests(Member $member, array $clientIds, CarbonImmutable $now): array;
}

<?php

namespace App\Modules\Clients\Contracts;

use App\Modules\Clients\Data\ClientSpokenNames;
use App\Modules\Clients\Data\ClientSummary;
use App\Modules\Clients\Data\ClientView;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Короткі дані клієнтів для інших модулів (арх. 3.2, правило 2): ім'я й телефон у списках записів і календарі.
 * Викликається в транзакції тенанта: RLS і TenantScope показують лише клієнтів поточного тенанта.
 */
interface ClientDirectory
{
    /**
     * Клієнти за id; невидимих (інший тенант, неіснуючий id) у результаті немає.
     *
     * @param  list<string>  $clientIds
     * @return array<string, ClientSummary> за id клієнта
     */
    public function summaries(array $clientIds): array;

    /**
     * Живий клієнт (не склеєний з іншим і не стертий) за id — для запису майстром (задача 1.2.5); інакше null.
     */
    public function live(string $clientId): ?ClientSummary;

    /**
     * Живий клієнт, якого учасник бачить (скоуп VisibleToActor, арх. 5.6: власник — усіх, майстер студії — клієнтів
     * зі своїми записами й створених ним), — для історії записів клієнта (задача 1.2.6); інакше null.
     */
    public function visibleTo(Member $member, string $clientId): ?ClientSummary;

    /**
     * visibleTo() для кількох клієнтів одним запитом — для рядків журналу дій (GET /action-log, задача 1.6.6): склеєних,
     * стертих, невидимих учаснику й неіснуючих у результаті немає.
     *
     * @param  list<string>  $clientIds
     * @return array<string, ClientSummary> за id клієнта
     */
    public function visibleSummaries(Member $member, array $clientIds): array;

    /**
     * Картка живого клієнта, якого учасник бачить (VisibleToActor), — для інструмента агента get_client (задача 1.5.5,
     * арх. 8.5.3); інакше null.
     */
    public function view(Member $member, string $clientId): ?ClientView;

    /**
     * Підзапит `select id` живих клієнтів, яких бачить майстер студії з цим staff_id (правило VisibleToActor: створені ним
     * і з записом до нього в будь-якому статусі), — для видимості розмов (арх. 5.6, задача 2.1.3): майстер бачить
     * розмови лише цих клієнтів, власник — усі.
     */
    public function idsVisibleToStaff(string $staffId): Builder;

    /**
     * Хто з цих клієнтів у чорному списку (арх. 4.5, 8.6.6) — для скриньки розмов (задача 2.1.3): мітка в розмові й
     * маршрутизація повідомлення без агента. Невидимих і неіснуючих у результаті немає.
     *
     * @param  list<string>  $clientIds
     * @return list<string>
     */
    public function blockedIds(array $clientIds): array;

    /**
     * Імена живих клієнтів, яких учасник бачить (VisibleToActor), для словника розпізнавання мовлення (арх. 8.3,
     * задача 1.5.3): клієнти із записом від $since (зокрема майбутнім) або створені від $since — до $limit, першими ті,
     * чий найближчий запис (чи створення) ближчий до $now.
     *
     * @return list<ClientSpokenNames>
     */
    public function spokenNames(Member $member, CarbonImmutable $now, CarbonImmutable $since, int $limit): array;
}

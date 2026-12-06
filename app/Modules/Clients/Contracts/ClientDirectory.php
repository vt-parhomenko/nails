<?php

namespace App\Modules\Clients\Contracts;

use App\Modules\Clients\Data\ClientSummary;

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
}

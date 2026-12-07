<?php

namespace App\Modules\Clients\Contracts;

use App\Modules\Clients\Data\ChannelIdentityView;

/**
 * Ідентичності клієнтів у каналах для інших модулів (арх. 3.2, 4.5): Messaging (кому й чи можна писати), Booking
 * (які записи бачить ідентичність за link_status), API розмов. Викликається в транзакції тенанта (RLS).
 */
interface ChannelIdentities
{
    /** Ідентичність поточного тенанта за id, інакше null. */
    public function find(string $identityId): ?ChannelIdentityView;

    /**
     * Ідентичності поточного тенанта за id (розмови скриньки, задача 2.1.3); невідомих у результаті немає.
     *
     * @param  list<string>  $identityIds
     * @return array<string, ChannelIdentityView> за id ідентичності
     */
    public function findMany(array $identityIds): array;

    /**
     * Ідентичності, прив'язані до клієнтів (будь-який link_status, крім unlinked).
     *
     * @param  list<string>  $clientIds
     * @return array<string, list<ChannelIdentityView>> за id клієнта
     */
    public function forClients(array $clientIds): array;
}

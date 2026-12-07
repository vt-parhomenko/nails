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
     * Ідентичності, прив'язані до клієнтів (будь-який link_status, крім unlinked).
     *
     * @param  list<string>  $clientIds
     * @return array<string, list<ChannelIdentityView>> за id клієнта
     */
    public function forClients(array $clientIds): array;
}

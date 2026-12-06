<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\ClientChanges;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Exceptions\ClientPhoneTaken;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Зміна картки клієнта (PATCH /api/v1/clients/{id}, арх. 4.5, 7.4) за семантикою PATCH: ім'я, телефон, нотатки.
 *
 * - Живий клієнт під FOR UPDATE, версія має збігатися з If-Match — інакше VersionConflict (412).
 * - Новий номер — phone_source = staff (номер, внесений майстром, арх. 4.5), підтвердження телефону скидається.
 *   Номер іншого живого клієнта — ClientPhoneTaken (422): таких клієнтів склеюють.
 * - Нічого не змінилося — нічого не пишеться. Інакше version++, action_log client.update з переліком змінених полів
 *   (без значень: там ПД) і ClientsChanged.
 */
final readonly class UpdateClient
{
    private const array FIELDS = ['display_name', 'phone_e164', 'notes'];

    public function __construct(private ClientSideEffects $effects) {}

    /**
     * @throws ClientNotFound
     * @throws VersionConflict
     * @throws ClientPhoneTaken
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $clientId,
        int $expectedVersion,
        ClientChanges $changes,
        ActorKind $actor,
        ?string $staffId,
        ?string $userId = null,
    ): void {
        $row = ClientRows::lockLive($db, $tenantId, $clientId);

        if ((int) $row->version !== $expectedVersion) {
            throw new VersionConflict('client', $expectedVersion, (int) $row->version);
        }

        $update = [];

        foreach (self::FIELDS as $field) {
            if ($changes->has($field) && $changes->attributes[$field] !== $row->{$field}) {
                $update[$field] = $changes->attributes[$field];
            }
        }

        if ($update === []) {
            return;
        }

        if (array_key_exists('phone_e164', $update)) {
            $update['phone_source'] = $update['phone_e164'] === null ? null : CreateClient::PHONE_SOURCE_STAFF;
            $update['phone_verified_at'] = null;
        }

        try {
            $db->table('clients')->where('tenant_id', $tenantId)->where('id', $clientId)->update([
                ...$update,
                'version' => $db->raw('version + 1'),
                'updated_at' => $db->raw('now()'),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new ClientPhoneTaken;
        }

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'client',
            entityId: $clientId,
            operation: 'client.update',
            after: ['changed' => array_values(array_intersect(self::FIELDS, array_keys($update)))],
            versionAfter: $expectedVersion + 1,
            userId: $userId,
        );

        $this->effects->changed($tenantId, [$clientId]);
    }
}

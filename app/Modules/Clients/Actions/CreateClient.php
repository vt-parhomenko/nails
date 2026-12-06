<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\NewClient;
use App\Modules\Clients\Exceptions\ClientPhoneTaken;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Новий клієнт від майстра (POST /api/v1/clients, арх. 4.5, 7.4; агент — propose_create_client, 1.5).
 *
 * - Номер, внесений майстром, — phone_source = staff; first_channel = staff_app; created_by_staff_id — хто створив
 *   (майстер студії бачить створених ним клієнтів, арх. 5.6).
 * - Номер, який уже має живий клієнт тенанта, — ClientPhoneTaken (422): двох живих клієнтів з одним номером не буває.
 *   INSERT … ON CONFLICT DO NOTHING на clients_phone_unique, тож паралельне створення з тим самим номером не дає ні
 *   двох клієнтів, ні 500.
 * - action_log client.create — без імені, телефону й нотаток (ПД у журнал не кладемо); подія ClientsChanged.
 */
final readonly class CreateClient
{
    public const string PHONE_SOURCE_STAFF = 'staff';

    public const string FIRST_CHANNEL_STAFF_APP = 'staff_app';

    public function __construct(private ClientSideEffects $effects) {}

    /**
     * @throws ClientPhoneTaken
     */
    public function handle(Connection $db, string $tenantId, NewClient $data, ActorKind $actor, ?string $staffId, ?string $userId = null): string
    {
        $id = (string) Str::uuid7();

        $inserted = $db->selectOne(<<<'SQL'
            insert into clients (id, tenant_id, display_name, phone_e164, phone_source, notes, first_channel, created_by_staff_id, created_at, updated_at)
            values (?, ?, ?, ?, ?, ?, ?, ?, now(), now())
            on conflict (tenant_id, phone_e164) where phone_e164 is not null and merged_into_id is null and erased_at is null
            do nothing
            returning id
            SQL, [
            $id, $tenantId, $data->displayName, $data->phoneE164, $data->phoneE164 === null ? null : self::PHONE_SOURCE_STAFF,
            $data->notes, self::FIRST_CHANNEL_STAFF_APP, $staffId,
        ]);

        if (! is_object($inserted)) {
            throw new ClientPhoneTaken;
        }

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'client',
            entityId: $id,
            operation: 'client.create',
            after: ['has_phone' => $data->phoneE164 !== null, 'has_notes' => $data->notes !== null, 'first_channel' => self::FIRST_CHANNEL_STAFF_APP],
            versionAfter: 1,
            userId: $userId,
        );

        $this->effects->changed($tenantId, [$id]);

        return $id;
    }
}

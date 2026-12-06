<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;

/**
 * Чорний список (POST /api/v1/clients/{id}/block, арх. 4.5, 8.6.6; агент — propose_block_client, 1.5).
 *
 * Заблокований клієнт не записується сам у жодному каналі: публічний запис дає 422 contact_master (з аудитом через
 * pgsql_audit), клієнтський агент — шаблон «зв'яжіться з майстром» (етап 2). Майстер записати його може (8.5.3).
 * Блокування діє на клієнта після склейки, тож і за телефоном (4.5, правило 5).
 *
 * blocked_at — коли заблоковано вперше (повтор лише оновлює причину), blocked_by — майстер. Нічого не змінилося —
 * нічого не пишеться; інакше version++, action_log client.block (лише чи є причина: у тексті бувають ПД)
 * і ClientsChanged.
 */
final readonly class BlockClient
{
    public function __construct(private ClientSideEffects $effects) {}

    /**
     * @throws ClientNotFound
     */
    public function handle(Connection $db, string $tenantId, string $clientId, ?string $reason, ActorKind $actor, ?string $staffId, ?string $userId = null): void
    {
        $row = ClientRows::lockLive($db, $tenantId, $clientId);

        if ($row->blocked_at !== null && $row->blocked_reason === $reason) {
            return;
        }

        $db->table('clients')->where('tenant_id', $tenantId)->where('id', $clientId)->update([
            'blocked_at' => $db->raw('coalesce(blocked_at, now())'),
            'blocked_reason' => $reason,
            'blocked_by' => $row->blocked_at === null ? $staffId : $db->raw('blocked_by'),
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'client',
            entityId: $clientId,
            operation: 'client.block',
            before: ['blocked' => $row->blocked_at !== null],
            after: ['blocked' => true, 'has_reason' => $reason !== null],
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $this->effects->changed($tenantId, [$clientId]);
    }
}

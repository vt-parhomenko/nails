<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;

/**
 * Зняти з чорного списку (POST /api/v1/clients/{id}/unblock, арх. 4.5): клієнт знову записується сам. Не в списку —
 * нічого не пишеться; інакше причина й автор блокування прибираються, version++, action_log client.unblock
 * і ClientsChanged.
 */
final readonly class UnblockClient
{
    public function __construct(private ClientSideEffects $effects) {}

    /**
     * @throws ClientNotFound
     */
    public function handle(Connection $db, string $tenantId, string $clientId, ActorKind $actor, ?string $staffId, ?string $userId = null): void
    {
        $row = ClientRows::lockLive($db, $tenantId, $clientId);

        if ($row->blocked_at === null) {
            return;
        }

        $db->table('clients')->where('tenant_id', $tenantId)->where('id', $clientId)->update([
            'blocked_at' => null,
            'blocked_reason' => null,
            'blocked_by' => null,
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
            operation: 'client.unblock',
            before: ['blocked' => true],
            after: ['blocked' => false],
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $this->effects->changed($tenantId, [$clientId]);
    }
}

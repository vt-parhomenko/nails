<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Enums\IdentityLinkStatus;
use App\Modules\Clients\Exceptions\ChannelIdentityNotFound;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;

/**
 * Майстер роз'єднує ідентичність каналу з клієнтом (POST /api/v1/channel-identities/{id}/unlink, арх. 4.5, 7.4):
 * ідентичність стає unlinked (без клієнта) — у каналі видно лише записи, створені нею самою; розмова лишається, але
 * без клієнта (її бачить лише власник, арх. 5.6). Телефон ідентичності не стирається. Уже роз'єднана — без змін.
 * Журнал channel_identity.unlink без ПД; ClientsChanged колишнього клієнта.
 */
final readonly class UnlinkChannelIdentity
{
    public function __construct(private ClientSideEffects $effects) {}

    /**
     * @throws ChannelIdentityNotFound
     */
    public function handle(Connection $db, string $tenantId, string $identityId, ActorKind $actor, ?string $staffId, ?string $userId = null): void
    {
        $identity = $db->table('channel_identities')->where('tenant_id', $tenantId)->where('id', $identityId)->lockForUpdate()->first()
            ?? throw new ChannelIdentityNotFound($identityId);

        if ($identity->client_id === null) {
            return;
        }

        $db->table('channel_identities')->where('tenant_id', $tenantId)->where('id', $identityId)->update([
            'client_id' => null,
            'link_status' => IdentityLinkStatus::Unlinked->value,
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'channel_identity',
            entityId: $identityId,
            operation: 'channel_identity.unlink',
            before: ['client_id' => $identity->client_id, 'link_status' => $identity->link_status],
            after: ['client_id' => null, 'link_status' => IdentityLinkStatus::Unlinked->value, 'channel' => $identity->channel],
            userId: $userId,
        );

        $this->effects->changed($tenantId, [(string) $identity->client_id]);
    }
}

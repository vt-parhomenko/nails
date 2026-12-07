<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Enums\IdentityLinkStatus;
use App\Modules\Clients\Exceptions\ChannelIdentityNotFound;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;

/**
 * Майстер прив'язує ідентичність каналу до клієнта (POST /api/v1/channel-identities/{id}/link, арх. 4.5, 7.4):
 * «Можливо, це Олена» → «Об'єднати». Ідентичність стає by_staff: у каналі видно всі записи клієнта.
 *
 * Рядок ідентичності блокується раніше за рядок клієнта — той самий порядок, що в ResolveChannelIdentity. Розмова
 * ідентичності переходить до клієнта тригером БД. Ідентичність, уже надійно прив'язана саме до цього клієнта (verified
 * чи by_staff), не змінюється. Журнал channel_identity.link без ПД; ClientsChanged обох клієнтів.
 */
final readonly class LinkChannelIdentity
{
    public function __construct(private ClientSideEffects $effects) {}

    /**
     * @throws ChannelIdentityNotFound
     * @throws ClientNotFound
     */
    public function handle(Connection $db, string $tenantId, string $identityId, string $clientId, ActorKind $actor, ?string $staffId, ?string $userId = null): void
    {
        $identity = $db->table('channel_identities')->where('tenant_id', $tenantId)->where('id', $identityId)->lockForUpdate()->first()
            ?? throw new ChannelIdentityNotFound($identityId);
        ClientRows::lockLive($db, $tenantId, $clientId);

        $previous = IdentityLinkStatus::from((string) $identity->link_status);

        if ($identity->client_id === $clientId && $previous->trusted()) {
            return;
        }

        $db->table('channel_identities')->where('tenant_id', $tenantId)->where('id', $identityId)->update([
            'client_id' => $clientId,
            'link_status' => IdentityLinkStatus::ByStaff->value,
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'channel_identity',
            entityId: $identityId,
            operation: 'channel_identity.link',
            before: ['client_id' => $identity->client_id, 'link_status' => $previous->value],
            after: ['client_id' => $clientId, 'link_status' => IdentityLinkStatus::ByStaff->value, 'channel' => $identity->channel],
            userId: $userId,
        );

        $this->effects->changed($tenantId, array_values(array_filter([$clientId, $identity->client_id === null ? null : (string) $identity->client_id])));
    }
}

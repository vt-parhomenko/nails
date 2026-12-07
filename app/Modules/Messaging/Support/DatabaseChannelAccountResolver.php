<?php

namespace App\Modules\Messaging\Support;

use App\Platform\Http\RoutePatterns;
use App\Platform\Tenancy\Contracts\ChannelAccountResolver;
use App\Platform\Tenancy\ResolvedChannelAccount;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\DatabaseManager;

/**
 * Акаунт каналу за uuid з адреси вебхука через SECURITY DEFINER-функцію channel_account_route() (арх. 5.3, 5.5;
 * задача 2.1.1). Викликається middleware tenant.channel_account ще до транзакції тенанта — окремим запитом на з'єднанні
 * pgsql без контексту. Рядок, що не є uuid, до БД не доходить. Без стану, тож звичайне (не scoped) зв'язування.
 */
final readonly class DatabaseChannelAccountResolver implements ChannelAccountResolver
{
    public function __construct(private DatabaseManager $db) {}

    public function resolve(string $accountId): ?ResolvedChannelAccount
    {
        if (preg_match('/^'.RoutePatterns::UUID.'$/D', $accountId) !== 1) {
            return null;
        }

        $row = $this->db->connection(TenantDb::CONNECTION)->selectOne(
            'select tenant_id, channel, webhook_secret_hash, status from channel_account_route(?)',
            [$accountId],
        );

        $tenantId = is_object($row) ? ($row->tenant_id ?? null) : null;

        if (! is_string($tenantId)) {
            return null;
        }

        $hash = $row->webhook_secret_hash ?? null;

        return new ResolvedChannelAccount(
            tenantId: $tenantId,
            accountId: $accountId,
            channel: (string) ($row->channel ?? ''),
            webhookSecretHash: is_string($hash) ? $hash : null,
            status: (string) ($row->status ?? ''),
        );
    }
}

<?php

namespace App\Modules\Messaging\Jobs;

use App\Modules\Messaging\Actions\RouteInboundMessage as RouteMessage;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Маршрутизація вхідного повідомлення клієнтки (арх. 13.1, крок 5; задача 2.1.3) у черзі notifications (supervisor
 * fast, повтори з backoff): транзакція тенанта навколо handle(); повтор не дублює сповіщення (dedupe_key за
 * повідомленням).
 */
final class RouteInboundMessage implements ShouldQueue, TenantJob
{
    use Queueable;

    public function __construct(
        public readonly string $tenant,
        public readonly string $conversationId,
        public readonly string $messageId,
    ) {
        $this->onQueue('notifications');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(RouteMessage $route, DatabaseManager $db): void
    {
        $route->handle($db->connection(TenantDb::CONNECTION), $this->tenant, $this->conversationId, $this->messageId);
    }
}

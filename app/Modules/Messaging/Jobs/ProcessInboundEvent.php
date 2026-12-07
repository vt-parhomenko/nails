<?php

namespace App\Modules\Messaging\Jobs;

use App\Modules\Messaging\Actions\HandleInboundEvent;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Обробка вхідної події вебхука (арх. 13.1; задача 2.1.1): черга webhooks (supervisor fast, 5 спроб з backoff, арх. 9.4).
 * RunAsTenant відкриває транзакцію тенанта навколо handle(): ідентичність, склейка, розмова й повідомлення комітяться
 * разом із processed_at, тож повтор після збою не дублює нічого. Після останньої невдалої спроби подія отримує помилку
 * processing_failed (без тексту винятку: там можуть бути ПД).
 */
final class ProcessInboundEvent implements ShouldQueue, TenantJob
{
    use Queueable;

    public const string ERROR_FAILED = 'processing_failed';

    public function __construct(public readonly string $tenant, public readonly string $inboundEventId)
    {
        $this->onQueue('webhooks');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(HandleInboundEvent $handle, DatabaseManager $db): void
    {
        $handle->handle($db->connection(TenantDb::CONNECTION), $this->tenant, $this->inboundEventId, CarbonImmutable::now());
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantDb::class)->run($this->tenant, fn (Connection $db) => $db->table('inbound_events')
            ->where('tenant_id', $this->tenant)
            ->where('id', $this->inboundEventId)
            ->whereNull('processed_at')
            ->update(['error' => self::ERROR_FAILED]));
    }
}

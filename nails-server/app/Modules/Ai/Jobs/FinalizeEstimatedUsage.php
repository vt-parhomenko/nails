<?php

namespace App\Modules\Ai\Jobs;

use App\Modules\Ai\OpenRouter\AdminClient;
use App\Modules\Ai\OpenRouter\OpenRouterAdminError;
use App\Modules\Billing\Contracts\CostMeter;
use App\Platform\Tenancy\Jobs\ManualTenantTransactions;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Нічна звірка (ai:reconcile-costs, арх. 8.9 крок 5): усі оцінки OpenRouter тенанта без факту, старші за $before, —
 * у фактичну вартість з /generation. Генерації, якої OpenRouter не знає, лишаються оцінкою (журнал — warning).
 */
#[ManualTenantTransactions]
final class FinalizeEstimatedUsage implements ShouldQueue, TenantJob
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $tenant, public readonly string $before)
    {
        $this->onQueue('ai-maint');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(TenantDb $tenantDb, AdminClient $client, CostMeter $meter): void
    {
        /** @var list<string> $ids */
        $ids = $tenantDb->run($this->tenant, fn (Connection $db): array => $db->table('usage_events')
            ->where('tenant_id', $this->tenant)
            ->where('provider', 'openrouter')
            ->where('cost_status', 'estimated')
            ->where('status', '<>', 'refunded')
            ->where('created_at', '<', CarbonImmutable::parse($this->before)->utc()->format('Y-m-d H:i:s.uP'))
            ->orderBy('created_at')
            ->limit(500)
            ->pluck('external_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());

        foreach ($ids as $id) {
            try {
                $generation = $client->generation($id);
            } catch (OpenRouterAdminError $e) {
                if ($e->status === 0) {
                    return;
                }

                throw $e;
            }

            if ($generation !== null) {
                $meter->finalize($this->tenant, 'openrouter', $id, $generation->totalCostMicros);
            } else {
                logger()->warning('OpenRouter generation is unknown, the estimate stays.', ['tenant' => $this->tenant, 'generation' => $id]);
            }
        }
    }
}

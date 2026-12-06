<?php

namespace App\Modules\Ai\Jobs;

use App\Modules\Ai\OpenRouter\AdminClient;
use App\Modules\Ai\OpenRouter\OpenRouterAdminError;
use App\Modules\Billing\Contracts\CostMeter;
use App\Platform\Tenancy\Jobs\ManualTenantTransactions;
use App\Platform\Tenancy\Jobs\TenantJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Оцінка без usage.cost → фактична вартість (арх. 8.9, крок 5): GET /api/v1/generation?id= і CostMeter::finalize()
 * (різниця — adjustment у журналі). Генерація ще не з'явилася в OpenRouter (404) — повтор пізніше; після спроб оцінка
 * лишається, її підбере нічна звірка ai:reconcile-costs. Черга ai-maint (supervisor low).
 */
#[ManualTenantTransactions]
final class FinalizeGenerationCost implements ShouldQueue, TenantJob
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [120, 600];

    public function __construct(public readonly string $tenant, public readonly string $generationId)
    {
        $this->onQueue('ai-maint');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(AdminClient $client, CostMeter $meter): void
    {
        try {
            $generation = $client->generation($this->generationId);
        } catch (OpenRouterAdminError $e) {
            if ($e->status === 0) {
                return; // ключа немає (dev, тести без OpenRouter) — лишається оцінка
            }

            throw $e;
        }

        if ($generation === null) {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)] ?? 600);

            return;
        }

        $meter->finalize($this->tenant, 'openrouter', $this->generationId, $generation->totalCostMicros);
    }
}

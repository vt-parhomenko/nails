<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Actions\RecordKeyUsageSnapshot;
use App\Modules\Ai\Enums\OpenRouterKey;
use App\Modules\Ai\Events\CostReconciliationMismatch;
use App\Modules\Ai\Jobs\FinalizeEstimatedUsage;
use App\Modules\Ai\OpenRouter\AdminClient;
use App\Modules\Ai\OpenRouter\OpenRouterAdminError;
use App\Modules\Ai\Support\UsdMicros;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * ai:reconcile-costs — щодня о 03:00 за Києвом (арх. 8.9, кроки 5–6; 9.5):
 * 1. оцінки OpenRouter без usage.cost, старші за 10 хв, — у факт з /generation (FinalizeEstimatedUsage на тенант, ai-maint);
 * 2. на продакшні (ключ prod) — витрата ключа з минулого знімка проти usage_events OpenRouter за той самий проміжок
 *    (openrouter_usage_total()); розбіжність понад допуск — алерт власнику. Приписати тенанту витрату, якої немає в
 *    usage_events, звірка не може (OpenRouter не віддає генерації списком): алерт називає суму, розбір — вручну.
 */
final class ReconcileCostsCommand extends Command
{
    protected $signature = 'ai:reconcile-costs';

    protected $description = 'Finalize estimated OpenRouter costs and compare the prod key spend with usage_events';

    public function handle(AdminClient $client, DatabaseManager $db, Bus $bus, Events $events, RecordKeyUsageSnapshot $snapshot): int
    {
        $connection = $db->connection(TenantDb::CONNECTION);
        $now = CarbonImmutable::now();
        $before = $now->subMinutes(10);
        $tenants = $connection->select('select tenant_id from tenants_with_estimated_usage(?)', [$before->utc()->format('Y-m-d H:i:s.uP')]);

        foreach ($tenants as $row) {
            $bus->dispatch(new FinalizeEstimatedUsage((string) $row->tenant_id, $before->toIso8601String()));
        }

        $this->line((string) __('ai.reconcile.finalize', ['tenants' => count($tenants)]));

        if (config('ai.openrouter.key_name') !== OpenRouterKey::Prod->value) {
            return self::SUCCESS;
        }

        try {
            $hash = config('ai.openrouter.keys.prod.hash');
            $usage = $client->hasManagementKey() && is_string($hash) && $hash !== '' ? $client->key($hash) : $client->currentKey();
        } catch (OpenRouterAdminError $e) {
            $this->warn((string) __('ai.reconcile.skipped', ['reason' => $e->getMessage()]));

            return self::SUCCESS;
        }

        $result = $connection->transaction(fn (Connection $tx): array => $snapshot->handle($tx, OpenRouterKey::Prod, $usage->usageMicros, $now));

        if ($result['delta'] === null || $result['since'] === null) {
            $this->line((string) __('ai.reconcile.baseline'));

            return self::SUCCESS;
        }

        $recorded = (int) ($connection->selectOne('select openrouter_usage_total(?, ?) as total', [
            $result['since']->utc()->format('Y-m-d H:i:s.uP'),
            $now->utc()->format('Y-m-d H:i:s.uP'),
        ])->total ?? 0);
        $this->line((string) __('ai.reconcile.compared', [
            'openrouter' => bcdiv((string) $result['delta'], '1000000', 6),
            'recorded' => bcdiv((string) $recorded, '1000000', 6),
        ]));

        $tolerance = max(
            UsdMicros::fromDecimal(config()->string('ai.openrouter.reconcile_tolerance_usd', '0.05')) ?? 0,
            intdiv(max($result['delta'], $recorded) * config()->integer('ai.openrouter.reconcile_tolerance_percent', 5), 100),
        );

        if (abs($result['delta'] - $recorded) > $tolerance) {
            $events->dispatch(new CostReconciliationMismatch(
                $result['since']->toIso8601String(), $now->toIso8601String(), $result['delta'], $recorded,
            ));
        }

        return self::SUCCESS;
    }
}

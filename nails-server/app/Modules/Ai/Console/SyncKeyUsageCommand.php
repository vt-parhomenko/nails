<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Actions\RecordKeyUsageSnapshot;
use App\Modules\Ai\Enums\OpenRouterKey;
use App\Modules\Ai\OpenRouter\AdminClient;
use App\Modules\Ai\OpenRouter\OpenRouterAdminError;
use App\Modules\Billing\Actions\RecordSystemCost;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * openrouter:sync-key-usage — щодня о 09:00 за Києвом (арх. 8.2, 9.5): накопичена витрата ключів nonprod і bench з
 * Management API (GET /api/v1/keys/{hash}) → знімок ai_key_usage_snapshots, різниця з попереднім — у system_costs
 * (nonprod / stt_bench, source_id «ключ:дата»). Повтор того самого дня нічого не робить; перший знімок — лише база.
 */
final class SyncKeyUsageCommand extends Command
{
    protected $signature = 'openrouter:sync-key-usage';

    protected $description = 'Move the daily spend of the OpenRouter nonprod and bench keys into system_costs';

    public function handle(AdminClient $client, DatabaseManager $db, RecordKeyUsageSnapshot $snapshot, RecordSystemCost $systemCost): int
    {
        if (! $client->hasManagementKey()) {
            $this->warn((string) __('ai.keys.no_management_key'));

            return self::SUCCESS;
        }

        $connection = $db->connection(TenantDb::CONNECTION);
        $now = CarbonImmutable::now();
        $day = $now->setTimezone(config()->string('billing.timezone', 'Europe/Kyiv'))->toDateString();
        $failed = false;

        foreach ([OpenRouterKey::Nonprod, OpenRouterKey::Bench] as $key) {
            $hash = config("ai.openrouter.keys.{$key->value}.hash");
            $kind = $key->systemCostKind();

            if (! is_string($hash) || $hash === '' || $kind === null) {
                $this->warn((string) __('ai.keys.no_hash', ['key' => $key->value]));

                continue;
            }

            $sourceId = "{$key->value}:{$day}";

            if ($connection->table('system_costs')->where('kind', $kind->value)->where('source_id', $sourceId)->exists()) {
                continue;
            }

            try {
                $usage = $client->key($hash);
            } catch (OpenRouterAdminError $e) {
                $this->error((string) __('ai.keys.failed', ['key' => $key->value, 'error' => $e->getMessage()]));
                $failed = true;

                continue;
            }

            $connection->transaction(function (Connection $tx) use ($snapshot, $systemCost, $key, $kind, $usage, $now, $sourceId): void {
                $result = $snapshot->handle($tx, $key, $usage->usageMicros, $now);

                if ($result['delta'] === null) {
                    $this->line((string) __('ai.keys.baseline', ['key' => $key->value, 'usd' => bcdiv((string) $usage->usageMicros, '1000000', 6)]));

                    return;
                }

                $systemCost->handle($tx, $kind, $result['delta'], $sourceId, "OpenRouter key {$key->value} since {$result['since']?->toIso8601String()}");
                $this->line((string) __('ai.keys.usage', ['key' => $key->value, 'usd' => bcdiv((string) $result['delta'], '1000000', 6)]));
            });
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

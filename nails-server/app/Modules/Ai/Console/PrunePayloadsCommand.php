<?php

namespace App\Modules\Ai\Console;

use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * ai:prune-payloads — щодня о 00:20 за Києвом (арх. 9.6): видаляє прострочені сирі запити й відповіді LLM (ai_payloads,
 * 30 днів) усіх тенантів через prune_ai_payloads().
 */
final class PrunePayloadsCommand extends Command
{
    protected $signature = 'ai:prune-payloads';

    protected $description = 'Delete expired raw LLM requests and responses';

    public function handle(DatabaseManager $db): int
    {
        $count = (int) ($db->connection(TenantDb::CONNECTION)->selectOne('select prune_ai_payloads(?) as deleted', [
            CarbonImmutable::now()->utc()->format('Y-m-d H:i:s.uP'),
        ])->deleted ?? 0);

        $this->info((string) __('ai.payloads.pruned', ['count' => $count]));

        return self::SUCCESS;
    }
}

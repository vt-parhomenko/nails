<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Enums\OpenRouterKey;
use App\Modules\Ai\OpenRouter\AdminClient;
use App\Modules\Ai\OpenRouter\OpenRouterAdminError;
use App\Modules\Ai\Support\UsdMicros;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * openrouter:set-key-limits — щодня о 00:15 за Києвом (арх. 8.2, 8.9): щоденні ліміти ключів через Management API
 * (PATCH /api/v1/keys/{hash}, limit_reset: daily — скидання опівночі UTC). prod — prod_limit_factor (1,5) × сума
 * денних лімітів AI активних тенантів (tenants_daily_ai_cap_total(); кредити ≥ собівартості, бо націнка ≥ 1), не менше
 * $1; витрати evals, CI й staging у нього не входять. nonprod і bench — з конфігу.
 */
final class SetKeyLimitsCommand extends Command
{
    protected $signature = 'openrouter:set-key-limits {--dry-run : Лише показати ліміти}';

    protected $description = 'Update the daily limits of the OpenRouter prod, nonprod and bench keys through the Management API';

    private const int PROD_MINIMUM_MICROS = 1_000_000;

    public function handle(AdminClient $client, DatabaseManager $db): int
    {
        $caps = (int) ($db->connection(TenantDb::CONNECTION)->selectOne('select tenants_daily_ai_cap_total() as total')->total ?? 0);
        $factor = UsdMicros::numeric(config()->string('ai.openrouter.prod_limit_factor', '1.5'));
        $prod = max(self::PROD_MINIMUM_MICROS, UsdMicros::fromDecimal(bcdiv(bcmul((string) $caps, $factor, 6), '1000000', 12)) ?? 0);

        $limits = [
            OpenRouterKey::Prod->value => $prod,
            OpenRouterKey::Nonprod->value => UsdMicros::fromDecimal(config()->string('ai.openrouter.keys.nonprod.daily_limit_usd', '5')) ?? 0,
            OpenRouterKey::Bench->value => UsdMicros::fromDecimal(config()->string('ai.openrouter.keys.bench.daily_limit_usd', '2')) ?? 0,
        ];

        if (! $this->option('dry-run') && ! $client->hasManagementKey()) {
            $this->warn((string) __('ai.keys.no_management_key'));

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($limits as $key => $micros) {
            $hash = config("ai.openrouter.keys.{$key}.hash");
            $this->line((string) __('ai.keys.limit', ['key' => $key, 'limit' => bcdiv((string) $micros, '1000000', 2)]));

            if ($this->option('dry-run')) {
                continue;
            }

            if (! is_string($hash) || $hash === '') {
                $this->warn((string) __('ai.keys.no_hash', ['key' => $key]));

                continue;
            }

            try {
                $client->setDailyLimit($hash, $micros);
            } catch (OpenRouterAdminError $e) {
                $this->error((string) __('ai.keys.failed', ['key' => $key, 'error' => $e->getMessage()]));
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

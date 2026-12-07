<?php

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Actions\SyncAiModels;
use App\Modules\Billing\Data\AiModelInfo;
use App\Modules\Billing\Data\ModelSync;
use App\Modules\Billing\Support\OpenRouterCatalog;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * openrouter:sync-models — щодня о 04:00 за Києвом (арх. 8.2, 9.5): каталог OpenRouter (ціни, supported_parameters,
 * ZDR-ендпоінти, моделі STT) → ai_models однією транзакцією. Підозріло малий каталог (config billing.openrouter.min_models)
 * не застосовується. Перевірку параметрів ролей після синхронізації (ai:check-model-params) додає задача 1.5.2.
 */
final class SyncAiModelsCommand extends Command
{
    protected $signature = 'openrouter:sync-models';

    protected $description = 'Sync OpenRouter model prices, parameters and ZDR endpoints into ai_models';

    public function handle(OpenRouterCatalog $catalog, SyncAiModels $sync, DatabaseManager $db): int
    {
        try {
            $models = $catalog->fetch();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $minimum = config()->integer('billing.openrouter.min_models', 20);
        $llm = count(array_filter($models, fn (AiModelInfo $model): bool => $model->priceCompletion !== null));

        if ($llm < $minimum) {
            $this->error(sprintf('OpenRouter returned only %d priced models (minimum %d): ai_models is left as is.', $llm, $minimum));

            return self::FAILURE;
        }

        /** @var ModelSync $result */
        $result = $db->connection(TenantDb::CONNECTION)->transaction(
            fn (Connection $connection): ModelSync => $sync->handle($connection, $models, CarbonImmutable::now()),
        );

        $this->info(sprintf(
            'ai_models: %d models, %d new, %d changed, %d no longer listed.',
            $result->total, $result->inserted, $result->updated, $result->unlisted,
        ));

        return self::SUCCESS;
    }
}

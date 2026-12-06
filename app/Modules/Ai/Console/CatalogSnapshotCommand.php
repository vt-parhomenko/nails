<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Support\CatalogSnapshot;
use App\Modules\Billing\Actions\SyncAiModels;
use App\Modules\Billing\Contracts\ModelCatalog;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * ai:catalog-snapshot — знімок каталогу OpenRouter для моделей config/ai.php з ai_models (після openrouter:sync-models)
 * у resources/ai/catalog-snapshot.json: на ньому ai:check-model-params працює в CI. З --load — навпаки: dev без
 * інтернету (сервіс setup) завантажує знімок у порожню ai_models, щоб заглушка AI мала ціни для обліку.
 */
final class CatalogSnapshotCommand extends Command
{
    protected $signature = 'ai:catalog-snapshot
        {--load : Завантажити знімок у ai_models, якщо таблиця порожня}
        {--path= : Файл знімка (типово config ai.catalog_snapshot)}';

    protected $description = 'Write the OpenRouter catalog snapshot of the configured models, or load it into an empty ai_models';

    public function handle(ModelCatalog $catalog, DatabaseManager $db, SyncAiModels $sync): int
    {
        $path = (string) ($this->option('path') ?: config('ai.catalog_snapshot'));
        $connection = $db->connection(TenantDb::CONNECTION);

        if ($this->option('load')) {
            $count = $connection->table('ai_models')->count();

            if ($count > 0) {
                $this->info((string) __('ai.snapshot.skipped', ['count' => $count]));

                return self::SUCCESS;
            }

            $models = CatalogSnapshot::read($path)->all();
            $connection->transaction(fn (Connection $tx) => $sync->handle($tx, $models, CarbonImmutable::now()));
            $this->info((string) __('ai.snapshot.loaded', ['count' => count($models)]));

            return self::SUCCESS;
        }

        $models = [];

        foreach (CatalogSnapshot::configuredModels() as $modelId) {
            $model = $catalog->model($modelId);

            if ($model === null) {
                $this->error((string) __('ai.snapshot.missing_model', ['model' => $modelId]));

                return self::FAILURE;
            }

            $models[] = $model;
        }

        CatalogSnapshot::write($path, $models, CarbonImmutable::now('UTC')->toIso8601String());
        $this->info((string) __('ai.snapshot.written', ['path' => $path, 'count' => count($models)]));

        return self::SUCCESS;
    }
}

<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Catalog\Actions\SeedCatalog;
use App\Modules\Catalog\Data\CatalogSeedResult;
use App\Modules\Ops\Console\OperatorCommand;
use App\Platform\Tenancy\OpsDb;
use Illuminate\Database\Connection;

/**
 * catalog:seed (арх. 4.3.1, 14.7): глобальний довідник послуг з database/seeders/data/catalog_uk.php.
 * Пише через pgsql_ops (nails_app довідник лише читає, арх. 5.1, 5.5); повторний запуск нічого не дублює.
 *
 *   docker compose run --rm ops catalog:seed
 */
final class CatalogSeedCommand extends OperatorCommand
{
    public const string DATA_FILE = 'database/seeders/data/catalog_uk.php';

    protected $signature = 'catalog:seed';

    protected $description = 'Наповнити або оновити стандартний довідник послуг';

    public function handle(OpsDb $opsDb, SeedCatalog $seedCatalog): int
    {
        /** @var array{categories: list<array{code: string, name: string}>, services: list<array{code: string, category: string, name: string, kind: string, synonyms: list<string>}>, retired?: list<string>} $data */
        $data = require base_path(self::DATA_FILE);

        /** @var CatalogSeedResult $result */
        $result = $opsDb->run(fn (Connection $db): CatalogSeedResult => $seedCatalog->handle($db, $data));

        if (! $result->changed()) {
            $this->components->info(__('ops.catalog_seed.unchanged'));

            return self::SUCCESS;
        }

        $this->components->info(__('ops.catalog_seed.done', [
            'categories_inserted' => $result->categoriesInserted,
            'categories_updated' => $result->categoriesUpdated,
            'categories_deactivated' => $result->categoriesDeactivated,
            'services_inserted' => $result->servicesInserted,
            'services_updated' => $result->servicesUpdated,
            'services_deactivated' => $result->servicesDeactivated,
        ]));

        return self::SUCCESS;
    }
}

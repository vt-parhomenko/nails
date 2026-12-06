<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Clients\Actions\SeedNameVariants;
use App\Modules\Clients\Data\NameVariantsSeedResult;
use App\Modules\Ops\Console\OperatorCommand;
use App\Platform\Tenancy\OpsDb;
use Illuminate\Database\Connection;

/**
 * names:seed (арх. 4.1, 14.7): глобальний довідник розмовних форм імен з database/seeders/data/name_variants_uk.php
 * для пошуку клієнтів («Лена» → Олена). Пише через pgsql_ops (nails_app довідник лише читає, арх. 5.1, 5.5);
 * повторний запуск нічого не змінює.
 *
 *   docker compose run --rm ops names:seed
 */
final class NamesSeedCommand extends OperatorCommand
{
    public const string DATA_FILE = 'database/seeders/data/name_variants_uk.php';

    protected $signature = 'names:seed';

    protected $description = 'Наповнити або оновити довідник розмовних форм імен';

    public function handle(OpsDb $opsDb, SeedNameVariants $seed): int
    {
        /** @var array<string, list<string>> $data */
        $data = require base_path(self::DATA_FILE);

        /** @var NameVariantsSeedResult $result */
        $result = $opsDb->run(fn (Connection $db): NameVariantsSeedResult => $seed->handle($db, $data));

        $this->components->info($result->changed()
            ? __('ops.names_seed.done', ['inserted' => $result->inserted, 'deleted' => $result->deleted, 'total' => $result->total])
            : __('ops.names_seed.unchanged', ['total' => $result->total]));

        return self::SUCCESS;
    }
}

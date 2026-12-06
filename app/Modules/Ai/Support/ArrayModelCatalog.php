<?php

namespace App\Modules\Ai\Support;

use App\Modules\Billing\Contracts\ModelCatalog;
use App\Modules\Billing\Data\AiModelInfo;

/**
 * Каталог моделей у пам'яті — зі знімка (CatalogSnapshot): ai:check-model-params у CI працює без БД і без мережі.
 */
final readonly class ArrayModelCatalog implements ModelCatalog
{
    /** @var array<string, AiModelInfo> */
    private array $models;

    /**
     * @param  list<AiModelInfo>  $models
     */
    public function __construct(array $models)
    {
        $byId = [];

        foreach ($models as $model) {
            $byId[$model->modelId] = $model;
        }

        $this->models = $byId;
    }

    public function model(string $modelId): ?AiModelInfo
    {
        return $this->models[$modelId] ?? null;
    }

    /** @return list<AiModelInfo> */
    public function all(): array
    {
        return array_values($this->models);
    }
}

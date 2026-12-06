<?php

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Data\AiModelInfo;

/**
 * Каталог моделей OpenRouter із ai_models (openrouter:sync-models, арх. 8.2): ціни, supported_parameters і ZDR-ендпоінти —
 * для оцінки витрат і для параметрів запиту ролей (RequestParams, ai:check-model-params — задача 1.5.2).
 */
interface ModelCatalog
{
    /** Модель, яка є в каталозі OpenRouter, або null (невідома чи зникла з каталогу). */
    public function model(string $modelId): ?AiModelInfo;
}

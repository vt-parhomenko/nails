<?php

namespace App\Modules\Ai\Data;

/**
 * Метадані генерації OpenRouter (GET /api/v1/generation?id=): фактична вартість для оцінки без usage.cost
 * (арх. 8.9, крок 5), модель і провайдер, що відповіли.
 */
final readonly class Generation
{
    public function __construct(
        public string $id,
        public int $totalCostMicros,
        public ?string $model,
        public ?string $provider,
    ) {}
}

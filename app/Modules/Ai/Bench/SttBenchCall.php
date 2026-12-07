<?php

namespace App\Modules\Ai\Bench;

/**
 * Один виклик бенчу: фраза × варіант × повтор — розпізнаний текст або помилка, затримка, собівартість (usage.cost, або
 * оцінка, якщо її не було) і метрики фрази.
 *
 * @phpstan-type EntityHit array{type: string, text: string, found: bool}
 */
final readonly class SttBenchCall
{
    /**
     * @param  list<EntityHit>  $entities
     */
    public function __construct(
        public string $phraseId,
        public int $configIndex,
        public int $repeat,
        public ?string $text,
        public ?string $error,
        public int $latencyMs,
        public int $costMicros,
        public bool $costEstimated,
        public array $entities,
        public int $wordEdits,
        public int $wordCount,
        public int $charEdits,
        public int $charCount,
    ) {}

    public function ok(): bool
    {
        return $this->error === null;
    }
}

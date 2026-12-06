<?php

namespace App\Modules\Ai\Data;

use App\Modules\Billing\Enums\CostStatus;

/**
 * Крок LLM у межах ходу (майбутній рядок agent_steps, арх. 4.8): фактична модель і провайдер (запасна модель з models[]
 * видна тут), id генерації OpenRouter, виклики інструментів, токени й собівартість (usage.cost або оцінка).
 */
final readonly class AgentStep
{
    /**
     * @param  list<array{id: string, name: string, arguments: array<string, mixed>}>  $toolCalls
     */
    public function __construct(
        public int $seq,
        public string $model,
        public ?string $provider,
        public string $generationId,
        public string $finishReason,
        public string $text,
        public array $toolCalls,
        public int $promptTokens,
        public int $completionTokens,
        public int $costMicros,
        public CostStatus $costStatus,
        public int $latencyMs,
        public ?string $usageEventId,
    ) {}
}

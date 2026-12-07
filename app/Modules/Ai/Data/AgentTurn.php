<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Enums\AgentTurnError;
use App\Modules\Ai\Enums\AgentTurnInput;
use App\Modules\Ai\Enums\AgentTurnStatus;
use Carbon\CarbonImmutable;

/**
 * Хід агента майстра (agent_turns, арх. 4.8, 8.5.1; задача 1.5.5): вхід, контекст екрана, розпізнаний текст, відповідь
 * (текст і картка), стан і чим закінчився. GET /agent/turns/{id} віддає його застосунку для відновлення після
 * перепідключення (SSE не є джерелом істини, арх. 7.7).
 */
final readonly class AgentTurn
{
    /**
     * @param  array<string, mixed>  $context  екран застосунку: screen, date, appointment_id, client_id, staff_id, client_now
     * @param  array<string, mixed>|null  $answer  картка відповіді (card_schema 1)
     * @param  array<string, int>  $stageLatencies
     * @param  array<string, mixed>|null  $clarification  уточнювальне питання ходу {question, options} (задача 1.5.6)
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $sessionId,
        public string $userId,
        public string $staffId,
        public string $clientTurnId,
        public AgentTurnInput $input,
        public array $context,
        public ?string $transcript,
        public ?string $responseText,
        public ?array $answer,
        public AgentTurnStatus $status,
        public ?string $planId,
        public ?string $model,
        public bool $escalated,
        public ?AgentTurnError $error,
        public int $costMicros,
        public ?int $latencyMs,
        public array $stageLatencies,
        public CarbonImmutable $createdAt,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $finishedAt,
        public ?array $clarification = null,
    ) {}
}

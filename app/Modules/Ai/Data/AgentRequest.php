<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Contracts\AgentTool;
use App\Modules\Ai\Enums\AiRole;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * Один хід агента (чи перевірка охоронця) через AgentGateway: роль визначає ланцюжок моделей, параметри й бюджет
 * (арх. 8.4, 8.9); тенант — з контексту виклику, а не з аргументів моделі (арх. 8.0 п. 2).
 */
final readonly class AgentRequest
{
    /**
     * @param  list<AgentMessage>  $history  попередні обміни сесії
     * @param  list<AgentTool>  $tools
     * @param  (Closure(JsonSchema): array<string, mixed>)|null  $schema  структурована відповідь (охоронець)
     * @param  string|null  $turnId  хід (agent_turns з 1.5.5): session_id запиту й usage_events.turn_id
     * @param  int|null  $timeoutSeconds  скільки лишилося до межі ходу (менше за ai.roles.*.run_timeout, коли частину
     *                                    часу вже забрало STT: 45 с ходу + 2 × 15 с STT не вміщаються в 70 с Horizon)
     */
    public function __construct(
        public string $tenantId,
        public AiRole $role,
        public string $instructions,
        public string $prompt,
        public array $history = [],
        public array $tools = [],
        public ?Closure $schema = null,
        public ?string $turnId = null,
        public ?int $timeoutSeconds = null,
    ) {}
}

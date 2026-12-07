<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Data\AgentStep;
use App\Modules\Ai\Support\Redact;
use Illuminate\Database\Connection;

/**
 * Кроки LLM ходу в agent_steps (арх. 4.8; задача 1.5.5): фактична модель і провайдер, id генерації, виклики інструментів
 * з аргументами й результатами (телефони й токени замасковано SecretRedactor; імена клієнтів лишаються, як і в
 * ai_payloads), причина завершення, затримка й факт витрати. Кроки ескалації нумеруються далі з позначкою escalated.
 */
final class RecordAgentSteps
{
    /**
     * @param  list<AgentStep>  $steps
     * @param  list<list<array<string, mixed>|null>>  $results  результат кожного виклику кожного кроку (null — не виконано)
     */
    public function handle(Connection $db, string $tenantId, string $turnId, array $steps, array $results, int $firstSeq, bool $escalated): void
    {
        $rows = [];

        foreach ($steps as $i => $step) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'turn_id' => $turnId,
                'seq' => $firstSeq + $i,
                'escalated' => $escalated,
                'model' => $step->model,
                'provider' => $step->provider,
                'generation_id' => $step->generationId,
                'tool_calls' => json_encode(Redact::deep($step->toolCalls), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'tool_results' => json_encode(Redact::deep($results[$i] ?? []), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'finish_reason' => $step->finishReason,
                'latency_ms' => max(0, $step->latencyMs),
                'usage_event_id' => $step->usageEventId,
            ];
        }

        if ($rows !== []) {
            $db->table('agent_steps')->insert($rows);
        }
    }
}

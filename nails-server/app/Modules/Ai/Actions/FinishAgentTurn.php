<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\AgentTurnError;
use App\Modules\Ai\Enums\AgentTurnStatus;
use App\Modules\Ai\Support\AgentTurnRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Завершити хід агента майстра (задача 1.5.5): completed з відповіддю (текст, картка, уточнювальне питання 1.5.6) або
 * failed з кодом; модель, чи
 * була ескалація, собівартість ходу (сума usage_events ходу: STT і кроки LLM), затримки етапів. Лише активний хід:
 * скасований майстром посеред роботи лишається скасованим (false — результат не публікується).
 */
final class FinishAgentTurn
{
    /**
     * @param  array<string, mixed>|null  $answer
     * @param  array<string, int>  $stageLatencies
     * @param  array{question: string, options: list<string>}|null  $clarification  уточнювальне питання ходу (1.5.6)
     */
    public function handle(
        Connection $db,
        string $turnId,
        AgentTurnStatus $status,
        CarbonImmutable $now,
        ?string $responseText = null,
        ?array $answer = null,
        ?AgentTurnError $error = null,
        ?string $model = null,
        bool $escalated = false,
        array $stageLatencies = [],
        ?string $promptVersion = null,
        ?string $toolsVersion = null,
        ?array $clarification = null,
    ): bool {
        if (! in_array($status, [AgentTurnStatus::Completed, AgentTurnStatus::Failed], true) || ($status === AgentTurnStatus::Failed) !== ($error !== null)) {
            throw new LogicException('A turn finishes completed without an error or failed with one.');
        }

        $cost = (int) $db->table('usage_events')->where('turn_id', $turnId)->sum('cost_micros');
        $values = [
            'status' => $status->value,
            'response_text' => $responseText === null ? null : mb_substr($responseText, 0, 2000),
            'answer' => $answer === null ? null : json_encode($answer, JSON_UNESCAPED_UNICODE),
            'clarification' => $clarification === null ? null : json_encode($clarification, JSON_UNESCAPED_UNICODE),
            'error_code' => $error?->value,
            'escalated' => $escalated,
            'cost_micros' => $cost,
            'latency_ms' => $stageLatencies['total_ms'] ?? null,
            'stage_latencies' => json_encode((object) $stageLatencies),
            'finished_at' => AgentTurnRows::at($now),
        ];

        if ($model !== null) {
            $values['model'] = $model;
        }

        if ($promptVersion !== null) {
            $values['prompt_version'] = $promptVersion;
            $values['tools_version'] = $toolsVersion;
        }

        $finished = AgentTurnRows::updateActive($db, $turnId, $values, $now);

        if ($finished) {
            $db->table('agent_sessions')
                ->where('id', $db->table('agent_turns')->where('id', $turnId)->value('session_id'))
                ->update(['last_activity_at' => AgentTurnRows::at($now)]);
        } else {
            // Скасований посеред роботи хід: результату немає, але витрати й модель лишаються в журналі ходу.
            $db->table('agent_turns')->where('id', $turnId)->where('status', AgentTurnStatus::Cancelled->value)->update([
                'cost_micros' => $cost,
                'model' => $model,
                'escalated' => $escalated,
                'stage_latencies' => json_encode((object) $stageLatencies),
                'updated_at' => AgentTurnRows::at($now),
            ]);
        }

        return $finished;
    }
}

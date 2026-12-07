<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Data\AgentTurn;
use App\Modules\Ai\Enums\AgentTurnError;
use App\Modules\Ai\Enums\AgentTurnInput;
use App\Modules\Ai\Enums\AgentTurnStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Читання й зміна стану agent_turns у транзакції тенанта (RLS; задача 1.5.5). Перехід стану — лише з активного
 * (queued, transcribing, running): скасований хід задача вже не «оживить».
 */
final class AgentTurnRows
{
    public static function find(Connection $db, string $turnId): ?AgentTurn
    {
        $row = $db->table('agent_turns')->where('id', $turnId)->first();

        return $row instanceof stdClass ? self::view($row) : null;
    }

    public static function findForUser(Connection $db, string $turnId, string $userId): ?AgentTurn
    {
        $row = $db->table('agent_turns')->where('id', $turnId)->where('user_id', $userId)->first();

        return $row instanceof stdClass ? self::view($row) : null;
    }

    public static function status(Connection $db, string $turnId): ?AgentTurnStatus
    {
        $status = $db->table('agent_turns')->where('id', $turnId)->value('status');

        return is_string($status) ? AgentTurnStatus::from($status) : null;
    }

    /**
     * Змінити поля ходу, якщо він ще активний.
     *
     * @param  array<string, mixed>  $values
     */
    public static function updateActive(Connection $db, string $turnId, array $values, CarbonImmutable $now): bool
    {
        return $db->table('agent_turns')
            ->where('id', $turnId)
            ->whereIn('status', array_map(static fn (AgentTurnStatus $s): string => $s->value, AgentTurnStatus::active()))
            ->update($values + ['updated_at' => self::at($now)]) === 1;
    }

    public static function at(CarbonImmutable $moment): string
    {
        return $moment->utc()->format('Y-m-d H:i:s.uP');
    }

    private static function view(stdClass $row): AgentTurn
    {
        return new AgentTurn(
            id: (string) $row->id,
            tenantId: (string) $row->tenant_id,
            sessionId: (string) $row->session_id,
            userId: (string) $row->user_id,
            staffId: (string) $row->staff_id,
            clientTurnId: (string) $row->client_turn_id,
            input: AgentTurnInput::from((string) $row->input_type),
            context: self::object($row->context),
            transcript: $row->transcript === null ? null : (string) $row->transcript,
            responseText: $row->response_text === null ? null : (string) $row->response_text,
            answer: $row->answer === null ? null : self::object($row->answer),
            status: AgentTurnStatus::from((string) $row->status),
            planId: $row->plan_id === null ? null : (string) $row->plan_id,
            model: $row->model === null ? null : (string) $row->model,
            escalated: (bool) $row->escalated,
            error: $row->error_code === null ? null : AgentTurnError::tryFrom((string) $row->error_code) ?? AgentTurnError::InternalError,
            costMicros: (int) $row->cost_micros,
            latencyMs: $row->latency_ms === null ? null : (int) $row->latency_ms,
            stageLatencies: array_map('intval', self::object($row->stage_latencies)),
            createdAt: CarbonImmutable::parse((string) $row->created_at),
            startedAt: $row->started_at === null ? null : CarbonImmutable::parse((string) $row->started_at),
            finishedAt: $row->finished_at === null ? null : CarbonImmutable::parse((string) $row->finished_at),
            clarification: $row->clarification === null ? null : self::object($row->clarification),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) && ! array_is_list($decoded) ? $decoded : [];
    }
}

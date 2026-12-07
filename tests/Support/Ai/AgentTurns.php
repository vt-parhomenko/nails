<?php

namespace Tests\Support\Ai;

use Illuminate\Support\Str;
use Tests\Support\Schema\Seed;

/**
 * Ходи агента майстра для тестів (задача 1.5.5): сесія й хід (agent_turns) учасника напряму в БД — для тестів, яким
 * потрібен лише рядок ходу (voice_inputs.turn_id має FK на agent_turns).
 */
final class AgentTurns
{
    /**
     * @param  array{tenant: string, user: string, staff: string}  $member
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $member, array $attributes = []): string
    {
        $session = (string) Str::uuid7();
        $turn = (string) Str::uuid7();

        Seed::db()->table('agent_sessions')->insert([
            'id' => $session,
            'tenant_id' => $member['tenant'],
            'user_id' => $member['user'],
            'staff_id' => $member['staff'],
            'last_activity_at' => now(),
        ]);

        Seed::db()->table('agent_turns')->insert(array_merge([
            'id' => $turn,
            'tenant_id' => $member['tenant'],
            'actor' => 'master_agent',
            'session_id' => $session,
            'user_id' => $member['user'],
            'staff_id' => $member['staff'],
            'client_turn_id' => (string) Str::uuid7(),
            'input_type' => 'voice_server',
            'status' => 'completed',
        ], $attributes));

        return $turn;
    }
}

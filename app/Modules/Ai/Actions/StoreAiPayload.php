<?php

namespace App\Modules\Ai\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Сирий запит і відповідь кроку LLM (ai_payloads, арх. 4.8) для налагодження й evals: один рядок на факт витрати,
 * строк — ai.payloads.ttl_days (30, арх. 9.6), прострочені видаляє ai:prune-payloads. Телефони й токени в рядках
 * маскуються (SecretRedactor), імена — ні: тому строк короткий.
 */
final class StoreAiPayload
{
    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $response
     */
    public function handle(Connection $db, string $tenantId, string $usageEventId, array $request, array $response, CarbonImmutable $now): void
    {
        $db->table('ai_payloads')->insertOrIgnore([
            'usage_event_id' => $usageEventId,
            'tenant_id' => $tenantId,
            'request' => json_encode((object) $request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'response' => json_encode((object) $response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => $now->utc()->format('Y-m-d H:i:s.uP'),
            'expires_at' => $now->addDays(max(1, config()->integer('ai.payloads.ttl_days', 30)))->utc()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}

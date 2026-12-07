<?php

namespace App\Platform\Audit;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Запис у журнал змін action_log (арх. 4.8): append-only, nails_app лише додає рядки.
 *
 * Пише на з'єднанні викликача в його транзакції тенанта: зміна й запис журналу комітяться разом. Аудит, що має
 * пережити відкат запиту (спроба запису від клієнта з чорного списку), пишеться так само, але через
 * TenantDb::audit() на з'єднанні pgsql_audit (арх. 5.4).
 *
 * Поля плану агента й відкату (plan_id, item_id, inverse, reversible, undoes_log_id; задача 1.5.6) заповнює
 * ActionLogScope, якщо зміну виконує пункт плану (PlanExecutor): журнал append-only, тож лише під час вставки.
 * У before/after — стан сутності без зайвих ПД: імена й телефони клієнтів сюди не кладемо.
 */
final class ActionLog
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(
        Connection $db,
        string $tenantId,
        ActorKind $actor,
        ?string $actorId,
        string $entityType,
        string $entityId,
        string $operation,
        ?array $before = null,
        ?array $after = null,
        ?int $versionAfter = null,
        ?string $userId = null,
    ): string {
        $id = (string) Str::uuid7();
        $plan = app(ActionLogScope::class)->columns(new LoggedChange($id, $entityType, $entityId, $operation, $before, $after, $versionAfter));

        $db->table('action_log')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'occurred_at' => $db->raw('now()'),
            'actor_type' => $actor->value,
            'actor_id' => $actorId,
            'user_id' => $userId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'operation' => $operation,
            'before' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'version_after' => $versionAfter,
            ...$plan,
        ]);

        return $id;
    }
}

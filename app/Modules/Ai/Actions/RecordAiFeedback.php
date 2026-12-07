<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\AiFeedbackKind;
use Illuminate\Database\Connection;

/**
 * Відгук майстра на роботу агента (ai_feedback, арх. 4.8, 8.10; задача 1.5.6): правка пункту картки, відхилений план
 * чи виправлена стенограма — джерело датасетів evals. Append-only, у транзакції викликача.
 */
final class RecordAiFeedback
{
    /**
     * @param  array<string, mixed>  $diff
     */
    public function handle(Connection $db, string $tenantId, AiFeedbackKind $kind, array $diff, ?string $turnId = null, ?string $planId = null, ?string $itemId = null, ?string $userId = null): void
    {
        $db->table('ai_feedback')->insert([
            'tenant_id' => $tenantId,
            'turn_id' => $turnId,
            'plan_id' => $planId,
            'item_id' => $itemId,
            'user_id' => $userId,
            'kind' => $kind->value,
            'diff' => json_encode((object) $diff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'created_at' => $db->raw('now()'),
        ]);
    }
}

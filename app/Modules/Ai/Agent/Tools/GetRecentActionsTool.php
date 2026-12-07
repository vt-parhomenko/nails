<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\PlanUndo;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * get_recent_actions (арх. 8.5.3, 8.5.6): останні виконані плани цього користувача — контекст для відкату («верни як
 * було»): коли, що, чи відкочено, чи можна відкотити (лише останній, ≤ 24 год).
 */
final class GetRecentActionsTool extends MasterTool
{
    public function name(): string
    {
        return 'get_recent_actions';
    }

    public function description(): string
    {
        return 'Останні виконані дії агента (плани) цього майстра: коли, що зроблено, чи відкочено й чи можна відкотити останню.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(10)->description('Скільки планів, типово 5')];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.get_recent_actions');
    }

    protected function run(Connection $db, array $arguments): array
    {
        $member = $this->ctx()->member;
        $ids = $db->table('action_plans')
            ->where('created_by_user_id', $member->userId)
            ->whereIn('status', [PlanStatus::Executed->value, PlanStatus::PartiallyExecuted->value, PlanStatus::Reverted->value])
            ->whereNotNull('executed_at')
            ->orderByDesc('executed_at')
            ->limit(self::int($arguments, 'limit', 5, 1, 10))
            ->pluck('id');
        $plans = [];

        foreach ($ids as $id) {
            $plan = PlanRows::find($db, (string) $id);

            if ($plan === null) {
                continue;
            }

            $plans[] = [
                'executed_at' => $plan->executedAt?->setTimezone($this->ctx()->timezone())->format('Y-m-d H:i'),
                'title' => $plan->title,
                'origin' => $plan->origin->value,
                'status' => $plan->status->value,
                'items' => array_map(static fn (array $row): string => (string) $row['summary_uk'], $this->overview($plan)),
                'undo_available' => PlanUndo::refusal($db, $member, $plan, $this->ctx()->now) === null,
            ];
        }

        return ['plans' => $plans];
    }
}

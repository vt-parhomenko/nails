<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Відкат останнього плану агента (арх. 8.5.6; задача 1.5.6): лише останній виконаний план цього користувача, не
 * старший за ai.master.undo_hours (24 год [П]), не план відкату (відкат відкату не підтримується) і ще не відкочений.
 * Пункти відкату — зворотні операції (action_log.inverse) змін плану у зворотному порядку, кожна — пункт undo однієї
 * атомарної групи; незворотні зміни — пункти-попередження.
 */
final class PlanUndo
{
    /**
     * Чому план не можна відкотити (код undo_conflict) або null.
     */
    public static function refusal(Connection $db, Member $member, ActionPlan $plan, CarbonImmutable $now): ?string
    {
        if ($plan->origin === PlanOrigin::Undo) {
            return 'undo_of_undo';
        }

        if ($plan->status === PlanStatus::Reverted || $plan->revertedByPlanId !== null) {
            return 'already_reverted';
        }

        if (! $plan->status->isExecuted() || $plan->executedAt === null) {
            return 'not_executed';
        }

        if ($plan->executedAt->lessThan($now->subHours(max(1, (int) config('ai.master.undo_hours', 24))))) {
            return 'expired';
        }

        return self::lastExecutedId($db, $member) === $plan->id ? null : 'not_last';
    }

    /** Останній виконаний план користувача (будь-якого походження) або null. */
    public static function lastExecutedId(Connection $db, Member $member): ?string
    {
        $id = $db->table('action_plans')
            ->where('created_by_user_id', $member->userId)
            ->whereIn('status', [PlanStatus::Executed->value, PlanStatus::PartiallyExecuted->value, PlanStatus::Reverted->value])
            ->whereNotNull('executed_at')
            ->orderByDesc('executed_at')
            ->orderByDesc('id')
            ->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * Пункти відкату плану: зворотні операції у зворотному порядку змін + попередження про незворотні.
     *
     * @return list<PlanItem>
     */
    public static function items(Connection $db, ActionPlan $plan, int $firstSeq): array
    {
        $rows = $db->table('action_log')
            ->where('plan_id', $plan->id)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get(['id', 'operation', 'entity_type', 'entity_id', 'inverse', 'reversible']);
        $items = [];
        $seq = $firstSeq;
        $irreversible = [];

        foreach ($rows as $row) {
            /** @var stdClass $row */
            if ((bool) $row->reversible && is_string($row->inverse)) {
                $items[] = new PlanItem(null, $seq++, 'undo', PlanItemType::Undo, [
                    'log_id' => (string) $row->id,
                    'operation' => (string) $row->operation,
                    'inverse' => json_decode($row->inverse, true),
                ]);
            } elseif (in_array((string) $row->operation, ['client.create', 'schedule_template.set'], true)) {
                $irreversible[(string) $row->operation] = true;
            }
        }

        foreach ($plan->items as $item) {
            if ($item->type === PlanItemType::SendBroadcast && $item->execStatus === ItemExecStatus::Executed) {
                $irreversible['broadcast'] = true;
            }
        }

        foreach (array_keys($irreversible) as $what) {
            $items[] = new PlanItem(null, $seq++, 'undo', PlanItemType::Undo, [
                'inverse' => ['op' => 'irreversible'],
                'note' => (string) __('agent.plan.irreversible.'.str_replace('.', '_', $what)),
            ]);
        }

        return $items;
    }
}

<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\PlanUndo;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_undo_last (арх. 8.5.3, 8.5.6) → план відкату (origin = undo) останнього виконаного плану цього користувача:
 * зворотні пункти у зворотному порядку з пробним прогоном («верни як було»). Лише останній план, не старший за 24 год,
 * не план відкату; майстер підтверджує картку відкату сам.
 */
final class ProposeUndoLastTool extends ProposalTool
{
    private ?string $undoes = null;

    public function name(): string
    {
        return 'propose_undo_last';
    }

    public function description(): string
    {
        return 'Запропонувати відкат останньої виконаної дії агента («верни як було»): сервер сам будує зворотні дії останнього плану (не старшого за 24 год). Не поєднуй з іншими пропозиціями.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_undo');
    }

    protected function origin(): PlanOrigin
    {
        return PlanOrigin::Undo;
    }

    protected function undoesPlanId(Connection $db): ?string
    {
        return $this->undoes;
    }

    protected function items(Connection $db, array $arguments): array
    {
        $member = $this->ctx()->member;
        $id = PlanUndo::lastExecutedId($db, $member);
        $plan = $id === null ? null : PlanRows::find($db, $id);

        if ($plan === null) {
            throw new ToolError('nothing_to_undo', (string) __('agent.plan.problem.undo_nothing'));
        }

        $refusal = PlanUndo::refusal($db, $member, $plan, $this->ctx()->now);

        if ($refusal !== null) {
            throw new ToolError('undo_'.$refusal, (string) __('agent.plan.problem.undo_'.$refusal));
        }

        $this->undoes = $plan->id;

        return PlanUndo::items($db, $plan, 1);
    }
}

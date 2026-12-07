<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\Plans;
use App\Modules\Ai\Support\AgentTurnRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Чернетка плану одного ходу агента майстра (арх. 8.5.1 кроки 6–7, 8.5.4; задача 1.5.6). Інструменти propose_*,
 * draft_broadcast, propose_undo_last і remove_plan_item додають чи прибирають пункти; кожна зміна — пробний прогін
 * усього плану (Plans::revalidate) і збереження рядків draft. Майстер чернетки не бачить: план стає proposed і
 * приходить карткою (turn.plan) лише після ходу (finalize). Хід, що не дав плану (скасовано, помилка, бюджет, ескалація
 * починає заново), — чернетку відкинуто (discarded).
 *
 * Уточнення (арх. 8.5.1, «Одночасність»): якщо в сесії відкритий план, перша зміна копіює його пункти в нову чернетку
 * (ті самі seq) — модель бачить їх у контексті й може додати пункт чи прибрати (remove_plan_item). Після ходу відкритий
 * план стає superseded.
 *
 * Ще тут: скільки невалідних пропозицій поспіль (дві — ескалація на сильнішу модель, арх. 8.4), уточнювальне питання
 * ходу (ask_clarification → turn.clarification) і попередження картки про підозрілий текст від клієнток, який прочитав
 * хід (UntrustedText, задача 1.5.8).
 */
final class PlanDraft
{
    private ?ActionPlan $plan = null;

    private int $invalidStreak = 0;

    /** @var array{question: string, options: list<string>}|null */
    private ?array $clarification = null;

    /** @var list<array{source: string, label: string, signals: list<string>}> попередження відкритого плану, який уточнює хід */
    private array $inherited = [];

    public function __construct(
        private readonly MasterContext $ctx,
        private readonly Plans $plans,
        private readonly UntrustedText $untrusted = new UntrustedText,
    ) {}

    /**
     * Додати пункти й перевірити весь план.
     *
     * @param  list<PlanItem>  $items  seq проставляє чернетка (якщо 0)
     */
    public function add(Connection $db, array $items, PlanOrigin $origin = PlanOrigin::MasterAgent, ?string $undoesPlanId = null): ActionPlan
    {
        $plan = $this->plan($db, $origin, $undoesPlanId);
        $now = CarbonImmutable::now();

        foreach ($items as $item) {
            if ($item->seq === 0) {
                $item->seq = $plan->nextSeq();
            }

            if ($item->groupKey === '') {
                $item->groupKey = 'g'.$item->seq;
            }

            PlanRows::insertItem($db, $plan->tenantId, $plan->id, $item, $now);
            $plan->items[] = $item;
        }

        return $this->check($db, $plan);
    }

    /** Прибрати пункт («ні, Надю не треба»). */
    public function remove(Connection $db, int $seq): ActionPlan
    {
        $plan = $this->plan($db);
        $item = $plan->item($seq);

        if ($item === null || $item->removed) {
            throw new ToolError('unknown_item', (string) __('agent.tools.unknown_item', ['seq' => $seq]));
        }

        $item->removed = true;

        return $this->check($db, $plan);
    }

    /** Пункт за seq: з чернетки, а якщо її ще немає — з відкритого плану сесії (для групування з ним). */
    public function current(Connection $db): ?ActionPlan
    {
        return $this->plan ?? $this->openPlan($db);
    }

    public function hasItems(): bool
    {
        return $this->plan !== null && $this->plan->visibleItems() !== [];
    }

    public function origin(): ?PlanOrigin
    {
        return $this->plan?->origin;
    }

    /** Пропозиція з помилкою (ToolError): дві поспіль — ескалація (арх. 8.4). */
    public function invalid(): void
    {
        $this->invalidStreak++;
    }

    public function valid(): void
    {
        $this->invalidStreak = 0;
    }

    public function shouldEscalate(): bool
    {
        return $this->invalidStreak >= 2;
    }

    /**
     * @param  list<string>  $options
     */
    public function ask(string $question, array $options): void
    {
        $this->clarification = ['question' => $question, 'options' => $options];
    }

    /**
     * @return array{question: string, options: list<string>}|null
     */
    public function clarification(): ?array
    {
        return $this->clarification;
    }

    /**
     * Почати заново (ескалація): чернетку відкинуто, лічильник і питання скинуто.
     */
    public function restart(Connection $db): void
    {
        $this->discard($db);
        $this->invalidStreak = 0;
        $this->clarification = null;
    }

    /** Хід не дав плану: чернетку відкинуто. */
    public function discard(Connection $db): void
    {
        if ($this->plan !== null) {
            PlanRows::update($db, $this->plan->id, ['status' => PlanStatus::Discarded->value], CarbonImmutable::now());
            $this->plan = null;
        }
    }

    /**
     * Хід завершився: чернетка з пунктами стає пропозицією (proposed, строк ai.master.plan_ttl_minutes), відкритий план
     * сесії, який вона уточнює, — superseded; план стає відкритим планом сесії й планом ходу. Порожня — відкинута.
     */
    public function finalize(Connection $db, CarbonImmutable $now): ?ActionPlan
    {
        $plan = $this->plan;

        if ($plan === null) {
            return null;
        }

        if ($plan->visibleItems() === []) {
            $this->discard($db);

            return null;
        }

        $this->notices($plan);
        $plan->status = PlanStatus::Proposed;
        $plan->expiresAt = $now->addMinutes(max(1, (int) config('ai.master.plan_ttl_minutes', 15)));
        $run = $this->plans->run($db, $this->ctx->member, $now);
        $this->plans->save($run, $plan, ['status' => PlanStatus::Proposed->value, 'expires_at' => AgentTurnRows::at($plan->expiresAt)]);

        $db->table('action_plans')
            ->where('session_id', $this->ctx->sessionId)
            ->where('id', '!=', $plan->id)
            ->where('status', PlanStatus::Proposed->value)
            ->update(['status' => PlanStatus::Superseded->value, 'updated_at' => AgentTurnRows::at($now)]);
        $db->table('agent_sessions')->where('id', $this->ctx->sessionId)->update(['open_plan_id' => $plan->id]);
        $db->table('agent_turns')->where('id', $this->ctx->turnId)->update(['plan_id' => $plan->id]);

        return $plan;
    }

    /**
     * Відкритий план сесії, який ще можна уточнити: proposed, не прострочений, цього користувача.
     */
    public function openPlan(Connection $db): ?ActionPlan
    {
        $id = $db->table('agent_sessions')->where('id', $this->ctx->sessionId)->value('open_plan_id');
        $plan = is_string($id) ? PlanRows::find($db, $id) : null;

        return $plan !== null && $plan->userId === $this->ctx->member->userId
            && $plan->effectiveStatus($this->ctx->now) === PlanStatus::Proposed ? $plan : null;
    }

    private function check(Connection $db, ActionPlan $plan): ActionPlan
    {
        $this->notices($plan);
        $run = $this->plans->run($db, $this->ctx->member, CarbonImmutable::now());
        $this->plans->revalidate($run, $plan);
        $this->plans->save($run, $plan);

        return $plan;
    }

    private function plan(Connection $db, PlanOrigin $origin = PlanOrigin::MasterAgent, ?string $undoesPlanId = null): ActionPlan
    {
        if ($this->plan !== null) {
            if ($this->plan->origin !== $origin && $this->plan->visibleItems() !== []) {
                throw new ToolError('mixed_plan', (string) __('agent.tools.mixed_plan'));
            }

            return $this->plan;
        }

        $open = $origin === PlanOrigin::MasterAgent ? $this->openPlan($db) : null;
        $open = $open !== null && $open->origin === PlanOrigin::MasterAgent ? $open : null;
        $now = CarbonImmutable::now();
        $id = PlanRows::insert($db, [
            'tenant_id' => $this->ctx->tenantId(),
            'origin' => $origin->value,
            'turn_id' => $this->ctx->turnId,
            'session_id' => $this->ctx->sessionId,
            'created_by_user_id' => $this->ctx->member->userId,
            'staff_id' => $this->ctx->member->staffId,
            'status' => PlanStatus::Draft->value,
            'undoes_plan_id' => $undoesPlanId,
        ], $now);
        $plan = PlanRows::find($db, $id) ?? throw new LogicException('A new plan is not visible.');

        foreach ($open?->visibleItems() ?? [] as $item) {
            $copy = new PlanItem(null, $item->seq, $item->groupKey, $item->type, $item->params, $item->status, $item->validation, $item->options, $item->selectedOption, $item->enabled);
            PlanRows::insertItem($db, $plan->tenantId, $plan->id, $copy, $now);
            $plan->items[] = $copy;
        }

        $this->inherited = $open === null ? [] : $open->notices;

        return $this->plan = $plan;
    }

    /**
     * Попередження картки (задача 1.5.8): підозрілий текст від клієнток, який прочитав цей хід і хід відкритого плану.
     */
    private function notices(ActionPlan $plan): void
    {
        $notices = [];

        foreach ([...$this->inherited, ...$this->untrusted->notices()] as $notice) {
            $notices[$notice['source'].':'.$notice['label']] = $notice;
        }

        $plan->notices = array_values($notices);
    }

    /**
     * Найгірший стан пунктів (для відповіді моделі).
     *
     * @param  list<PlanItem>  $items
     */
    public static function worst(array $items): ItemValidation
    {
        return array_reduce($items, static fn (ItemValidation $carry, PlanItem $item): ItemValidation => $carry->worst($item->status), ItemValidation::Ok);
    }
}

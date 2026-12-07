<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Enums\PlanConfirmedVia;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Events\ActionPlanChanged;
use App\Modules\Ai\Exceptions\PlanNotFound;
use App\Modules\Ai\Exceptions\UndoRejected;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\Plans;
use App\Modules\Ai\Plan\PlanUndo;
use App\Modules\Ai\Support\AgentTurnRows;
use App\Modules\Identity\Data\Member;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Відкат одразу (POST /agent/plans/{id}/undo — snackbar «Відмінити», журнал; арх. 8.5.6; задача 1.5.6): натискання вже
 * є явною дією, тож план відкату (origin = undo) створюється й виконується в тій самій транзакції. Лише останній
 * виконаний план користувача, не старший за 24 год, не план відкату й ще не відкочений; зворотні пункти у зворотному
 * порядку, усі разом (одна група): якщо хоч один не можна виконати (запис змінено після дії, слот зайнято, минуло
 * 24 год від скасування) — UndoRejected з карткою-поясненням, і нічого не змінюється (undo_conflict).
 */
final readonly class UndoPlan
{
    public function __construct(
        private Plans $plans,
        private TenantLocks $locks,
        private Dispatcher $events,
    ) {}

    /**
     * @throws PlanNotFound
     * @throws UndoRejected
     */
    public function handle(Connection $db, Member $member, string $planId, CarbonImmutable $now): ActionPlan
    {
        $plan = PlanRows::findForUser($db, $planId, $member->userId, lock: true) ?? throw new PlanNotFound;
        $refusal = PlanUndo::refusal($db, $member, $plan, $now);

        if ($refusal !== null) {
            throw new UndoRejected($refusal);
        }

        $items = PlanUndo::items($db, $plan, 1);

        if (array_filter($items, static fn (PlanItem $i): bool => ($i->params['inverse']['op'] ?? null) !== 'irreversible') === []) {
            throw new UndoRejected('nothing');
        }

        $undoId = PlanRows::insert($db, [
            'tenant_id' => $plan->tenantId,
            'origin' => PlanOrigin::Undo->value,
            'session_id' => $plan->sessionId,
            'created_by_user_id' => $member->userId,
            'staff_id' => $member->staffId,
            'status' => PlanStatus::Proposed->value,
            'undoes_plan_id' => $plan->id,
        ], $now);
        $undo = PlanRows::find($db, $undoId) ?? throw new LogicException('A new undo plan is not visible.');

        foreach ($items as $item) {
            PlanRows::insertItem($db, $plan->tenantId, $undo->id, $item, $now);
            $undo->items[] = $item;
        }

        $run = $this->plans->run($db, $member, $now, dryRun: false);
        [$dates, $schedule] = $this->plans->runner()->scopes($run, $undo);
        $this->locks->forPlan($db, $dates, $schedule);
        $undo->preconditionsHash = $this->plans->runner()->state($run, $undo);
        $this->plans->runner()->validate($run, $undo);

        if (array_filter($undo->items, static fn (PlanItem $i): bool => $i->status === ItemValidation::Conflict) !== []) {
            throw new UndoRejected('conflict', $this->plans->card($undo, $now, $run->timezone()));
        }

        $seqs = array_map(static fn (PlanItem $i): int => $i->seq, $undo->items);
        $this->plans->runner()->execute($run, $undo, $seqs);

        if (array_filter($undo->items, static fn (PlanItem $i): bool => $i->execStatus === ItemExecStatus::Failed) !== []) {
            throw new UndoRejected('conflict', $this->plans->card($undo, $now, $run->timezone()));
        }

        $undo->status = PlanStatus::Executed;
        $undo->confirmedAt = $now;
        $undo->executedAt = $now;
        $card = $this->plans->save($run, $undo, [
            'status' => PlanStatus::Executed->value,
            'confirmed_at' => AgentTurnRows::at($now),
            'confirmed_by' => $member->userId,
            'confirmed_via' => PlanConfirmedVia::Snackbar->value,
            'executed_at' => AgentTurnRows::at($now),
        ]);
        PlanRows::update($db, $plan->id, ['status' => PlanStatus::Reverted->value, 'reverted_by_plan_id' => $undo->id], $now);
        $this->events->dispatch(new ActionPlanChanged($plan->tenantId, $member->userId, $undo->id, 'plan.executed', $card));

        return $undo;
    }
}

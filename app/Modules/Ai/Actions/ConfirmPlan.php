<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\PlanConfirmedVia;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Events\ActionPlanChanged;
use App\Modules\Ai\Exceptions\PlanNotFound;
use App\Modules\Ai\Exceptions\PlanNotOpen;
use App\Modules\Ai\Exceptions\UndoRejected;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Ai\Plan\Plans;
use App\Modules\Ai\Support\AgentTurnRows;
use App\Modules\Identity\Data\Member;
use App\Platform\Tenancy\TenantDb;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Підтвердження плану (POST /agent/plans/{id}/confirm {version, item_seqs}, арх. 8.5.4; задача 1.5.6) — у транзакції
 * запиту (tenant.token, Idempotency-Key):
 * 1. план (FOR UPDATE) цього користувача, proposed, не прострочений, та сама версія — інакше 409 plan_stale /
 *    plan_expired зі свіжою карткою;
 * 2. advisory-lock усіх зачеплених майстрів і дат у порядку арх. 6.5 (TenantLocks::forPlan: для змін розкладу —
 *    ексклюзивні) — до повторної перевірки;
 * 3. повторна перевірка тим самим кодом без кешу доступності: стан передумов (preconditions_hash — записи й робочий час
 *    на зачеплені дати) і результат пробного прогону кожного підтвердженого пункту мають збігтися з тим, що бачив
 *    майстер. Інакше (клієнт щойно зайняв час, на закритий день з'явився запис) — нова версія плану зі свіжою карткою
 *    й 409 plan_stale: оновлення плану зберігається після відкату транзакції запиту (afterRollBack), щоб наступне
 *    «Підтвердити» порівнювало вже з показаною карткою;
 * 4. виконання групами в точках збереження (PlanRunner::execute), action_log з plan_id, item_id і inverse;
 * 5. executed чи partially_executed, confirmed_*, executed_at, ключ ідемпотентності; відкритий план сесії закрито;
 *    план відкату позначає відкочений план reverted; plan.executed.
 */
final readonly class ConfirmPlan
{
    public function __construct(
        private Plans $plans,
        private TenantLocks $locks,
        private TenantDb $tenantDb,
        private Dispatcher $events,
    ) {}

    /**
     * @param  list<int>|null  $seqs  підтверджені пункти (null — усі увімкнені)
     *
     * @throws PlanNotFound
     * @throws PlanNotOpen
     * @throws UndoRejected
     * @throws ValidationException
     */
    public function handle(Connection $db, Member $member, string $planId, int $version, ?array $seqs, string $idempotencyKey, PlanConfirmedVia $via, CarbonImmutable $now): ActionPlan
    {
        $plan = PlanRows::findForUser($db, $planId, $member->userId, lock: true) ?? throw new PlanNotFound;
        $run = $this->plans->run($db, $member, $now, dryRun: false);
        UpdatePlanItem::assertOpen($plan, $version, $now, fn (): array => $this->plans->card($plan, $now, $run->timezone()));
        $active = array_map(static fn (PlanItem $i): int => $i->seq, $plan->activeItems());
        $seqs = $seqs === null ? $active : array_values(array_unique($seqs));

        if ($seqs === [] || array_diff($seqs, $active) !== []) {
            throw ValidationException::withMessages(['item_seqs' => (string) __('agent.plan.confirm_unknown_items')]);
        }

        if (array_filter($plan->activeItems(), static fn (PlanItem $i): bool => in_array($i->seq, $seqs, true) && $i->status->blocksConfirm()) !== []) {
            throw ValidationException::withMessages(['item_seqs' => (string) __('agent.plan.confirm_unresolved')]);
        }

        [$dates, $schedule] = $this->plans->runner()->scopes($run, $plan, $seqs);
        $this->locks->forPlan($db, $dates, $schedule);
        $this->recheck($run, $plan, $seqs);

        $this->plans->runner()->execute($run, $plan, $seqs);
        $failed = array_filter($plan->items, static fn (PlanItem $i): bool => $i->execStatus === ItemExecStatus::Failed) !== [];
        $plan->status = $failed ? PlanStatus::PartiallyExecuted : PlanStatus::Executed;
        $plan->confirmedAt = $now;
        $plan->executedAt = $now;
        $card = $this->plans->save($run, $plan, [
            'status' => $plan->status->value,
            'confirmed_at' => AgentTurnRows::at($now),
            'confirmed_by' => $member->userId,
            'confirmed_via' => $via->value,
            'executed_at' => AgentTurnRows::at($now),
            'idempotency_key' => $idempotencyKey,
        ]);
        $db->table('agent_sessions')->where('open_plan_id', $plan->id)->update(['open_plan_id' => null]);

        if ($plan->origin === PlanOrigin::Undo && $plan->undoesPlanId !== null) {
            PlanRows::update($db, $plan->undoesPlanId, ['status' => PlanStatus::Reverted->value, 'reverted_by_plan_id' => $plan->id], $now);
        }

        $this->events->dispatch(new ActionPlanChanged($plan->tenantId, $member->userId, $plan->id, 'plan.executed', $card));

        return $plan;
    }

    /**
     * Повторна перевірка під lock-ами (арх. 8.5.4 п. 2): той самий стан передумов і той самий результат кожного
     * підтвердженого пункту, що бачив майстер; інакше — нова версія плану й 409.
     *
     * @param  list<int>  $seqs
     *
     * @throws PlanNotOpen
     * @throws UndoRejected
     */
    private function recheck(PlanRun $run, ActionPlan $plan, array $seqs): void
    {
        $shown = [];

        foreach ($plan->activeItems() as $item) {
            if (in_array($item->seq, $seqs, true)) {
                $shown[$item->seq] = $item->fingerprint();
            }
        }

        $state = $this->plans->runner()->state($run, $plan);
        $this->plans->runner()->validate($run, $plan, $seqs);
        $now = [];

        foreach ($plan->activeItems() as $item) {
            if (in_array($item->seq, $seqs, true)) {
                $now[$item->seq] = $item->fingerprint();
            }
        }

        $blocked = array_filter($plan->activeItems(), static fn (PlanItem $i): bool => in_array($i->seq, $seqs, true) && $i->status->blocksConfirm()) !== [];

        if ($state === $plan->preconditionsHash && $now === $shown && ! $blocked) {
            return;
        }

        $previous = $plan->version;
        $plan->preconditionsHash = $state;
        $plan->version++;
        $plan->title = $this->plans->cards()->title($plan);
        $card = $this->plans->card($plan, $run->now, $run->timezone());
        $plan->card = $card;
        $this->persistAfterRollback($run, $plan, $previous);

        if ($plan->origin === PlanOrigin::Undo && $blocked) {
            throw new UndoRejected('conflict', $card);
        }

        throw new PlanNotOpen(PlanNotOpen::STALE, $card);
    }

    /**
     * Відповідь 409 відкочує транзакцію запиту, а свіжа картка має лишитися версією плану: зберігаємо її окремою
     * транзакцією вже після відкату (якщо план тим часом ніхто не змінив).
     */
    private function persistAfterRollback(PlanRun $run, ActionPlan $plan, int $previousVersion): void
    {
        $tenantDb = $this->tenantDb;
        $now = $run->now;

        $run->db->afterRollBack(static function () use ($tenantDb, $plan, $previousVersion, $now): void {
            try {
                $tenantDb->run($plan->tenantId, static function (Connection $db) use ($plan, $previousVersion, $now): void {
                    $current = PlanRows::find($db, $plan->id, lock: true);

                    if ($current === null || $current->version !== $previousVersion || $current->status !== PlanStatus::Proposed) {
                        return;
                    }

                    PlanRows::saveItems($db, $plan->items, $now);
                    PlanRows::update($db, $plan->id, [
                        'version' => $plan->version,
                        'title' => mb_substr((string) $plan->title, 0, 300),
                        'preconditions_hash' => $plan->preconditionsHash,
                        'card' => $plan->card,
                    ], $now);
                });
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}

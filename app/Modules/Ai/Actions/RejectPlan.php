<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\AiFeedbackKind;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Events\ActionPlanChanged;
use App\Modules\Ai\Exceptions\PlanNotFound;
use App\Modules\Ai\Exceptions\PlanNotOpen;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\Plans;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;

/**
 * Відхилити план (POST /agent/plans/{id}/reject, арх. 7.4; задача 1.5.6): proposed → rejected, нічого не змінюється;
 * ai_feedback (rejected) з переліком пунктів — для датасетів; відкритий план сесії закрито; plan.updated. Повтор —
 * той самий план; прострочений, виконаний чи замінений — PlanNotOpen.
 */
final readonly class RejectPlan
{
    public function __construct(
        private Plans $plans,
        private RecordAiFeedback $feedback,
        private Dispatcher $events,
    ) {}

    /**
     * @throws PlanNotFound
     * @throws PlanNotOpen
     */
    public function handle(Connection $db, Member $member, string $planId, CarbonImmutable $now): ActionPlan
    {
        $plan = PlanRows::findForUser($db, $planId, $member->userId, lock: true) ?? throw new PlanNotFound;

        if ($plan->status === PlanStatus::Rejected) {
            return $plan;
        }

        $run = $this->plans->run($db, $member, $now);
        UpdatePlanItem::assertOpen($plan, $plan->version, $now, fn (): array => $this->plans->card($plan, $now, $run->timezone()));
        $plan->status = PlanStatus::Rejected;
        $card = $this->plans->save($run, $plan, ['status' => PlanStatus::Rejected->value]);
        $db->table('agent_sessions')->where('open_plan_id', $plan->id)->update(['open_plan_id' => null]);
        $this->feedback->handle($db, $plan->tenantId, AiFeedbackKind::Rejected, [
            'version' => $plan->version,
            'items' => $this->plans->cards()->overview($plan),
        ], $plan->turnId, $plan->id, userId: $member->userId);
        $this->events->dispatch(new ActionPlanChanged($plan->tenantId, $member->userId, $plan->id, 'plan.updated', $card));

        return $plan;
    }
}

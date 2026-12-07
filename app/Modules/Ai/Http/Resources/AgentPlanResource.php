<?php

namespace App\Modules\Ai\Http\Resources;

use App\Modules\Ai\Plan\ActionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * План дій агента (арх. 7.4, 8.5.4; задача 1.5.6): стан і картка card_schema 1 — те саме, що приходить подіями
 * turn.plan, plan.updated і plan.executed. Сум і витрат немає.
 *
 * @property-read ActionPlan $resource
 */
final class AgentPlanResource extends JsonResource
{
    /**
     * @param  array<string, mixed>  $card
     */
    public function __construct(private readonly ActionPlan $plan, private readonly array $card, private readonly CarbonImmutable $now)
    {
        parent::__construct($plan);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $plan = $this->plan;

        return [
            'id' => $plan->id,
            /** proposed — чекає підтвердження; executed / partially_executed; rejected; expired; superseded — замінено уточненням; reverted — відкочено. */
            'status' => $plan->effectiveStatus($this->now)->value,
            /** Версія картки: її передає confirm, а PATCH — у If-Match. */
            'version' => $plan->version,
            /** master_agent — з команди; undo — відкат іншого плану. */
            'origin' => $plan->origin->value,
            /** Хід, що дав план (null — план відкату зі snackbar). */
            'turn_id' => $plan->turnId,
            /** План, який цей відкочує. */
            'undoes_plan_id' => $plan->undoesPlanId,
            /** План відкату, що відкотив цей. */
            'reverted_by_plan_id' => $plan->revertedByPlanId,
            'expires_at' => $plan->expiresAt?->toIso8601String(),
            'executed_at' => $plan->executedAt?->toIso8601String(),
            /**
             * Картка card_schema 1: {kind: plan, plan_id, version, status, title, items: [{seq, group, type, status,
             * enabled, exec_status, blocks}], actions: {confirm_enabled, confirm_label, reject_label}, result}. Блоки —
             * header, lines, diff_row, toggle, choice, slot_chips, text_editable, warning, contact_action (арх. 8.5.4), у
             * кожного fallback_text: невідомий блок застосунок показує цим текстом.
             *
             * @var array<string, mixed>
             */
            'card' => (object) $this->card,
        ];
    }
}

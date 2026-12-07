<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\PlanDraft;
use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use Illuminate\Database\Connection;

/**
 * Інструмент пропозиції агента майстра (propose_*, draft_broadcast, арх. 8.5.3; задача 1.5.6): нічого не змінює,
 * лише додає пункти в чернетку плану ходу (PlanDraft) — з параметрами для доменної Action (id з ref сесії, а не від
 * моделі) — і робить пробний прогін усього плану тими самими Actions. Моделі повертає {item_seqs, status, summary_uk,
 * problem_uk, warnings_uk, alternatives, plan}, щоб вона могла виправитися; майстер бачить картку після ходу й
 * підтверджує її сам. Невалідний виклик (ToolError) рахується: два поспіль — ескалація на сильнішу модель (арх. 8.4).
 */
abstract class ProposalTool extends MasterTool
{
    /**
     * Пункти для чернетки (seq і група — 0 і '' за замовчуванням: проставить чернетка).
     *
     * @param  array<string, mixed>  $arguments
     * @return list<PlanItem>
     *
     * @throws ToolError
     */
    abstract protected function items(Connection $db, array $arguments): array;

    protected function origin(): PlanOrigin
    {
        return PlanOrigin::MasterAgent;
    }

    protected function undoesPlanId(Connection $db): ?string
    {
        return null;
    }

    protected function run(Connection $db, array $arguments): array
    {
        $items = $this->items($db, $arguments);

        if ($items === []) {
            throw new ToolError('nothing_to_propose', (string) __('agent.tools.nothing_to_propose'));
        }

        $plan = $this->kit->plan->add($db, $items, $this->origin(), $this->undoesPlanId($db));

        return $this->report($plan, $items);
    }

    protected function recorded(array $result): void
    {
        ($result['ok'] ?? false) === true ? $this->kit->plan->valid() : $this->kit->plan->invalid();
    }

    /**
     * @param  list<PlanItem>  $items
     * @return array<string, mixed>
     */
    protected function report(ActionPlan $plan, array $items): array
    {
        $overview = $this->overview($plan);
        $mine = array_values(array_filter($overview, static fn (array $row): bool => in_array($row['seq'], array_map(static fn (PlanItem $i): int => $i->seq, $items), true)));
        $alternatives = [];

        foreach ($items as $item) {
            foreach ($item->alternatives() as $slot) {
                $alternatives[] = ['date' => $slot['date'], 'time' => $slot['time']];
            }
        }

        return array_filter([
            'item_seqs' => array_map(static fn (PlanItem $i): int => $i->seq, $items),
            'status' => PlanDraft::worst($items)->value,
            'items' => $mine,
            'alternatives' => $alternatives === [] ? null : $alternatives,
            'plan' => $overview,
            'note_uk' => (string) __('agent.tools.proposed_note'),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Запис за ref, якщо учасник його бачить (інакше unknown_ref).
     */
    protected function appointment(Connection $db, mixed $ref): AppointmentDigest
    {
        $id = $this->resolve($db, AgentRefType::Appointment, $ref);

        return app(StaffAppointments::class)->digest($this->ctx()->member, $id) ?? throw ToolError::unknownRef($ref);
    }

    /**
     * Інтервали [{start, end}] з HH:MM і start < end.
     *
     * @return list<array{start: string, end: string}>
     */
    protected function intervals(mixed $list, string $key): array
    {
        $intervals = [];

        foreach (is_array($list) ? $list : [] as $interval) {
            $start = is_array($interval) ? $this->time($interval, 'start') : null;
            $end = is_array($interval) ? $this->time($interval, 'end') : null;

            if ($start === null || $end === null || $end <= $start) {
                throw ToolError::invalid("{$key}: start must be before end (HH:MM)");
            }

            $intervals[] = ['start' => $start, 'end' => $end];
        }

        return $intervals;
    }

    protected static function weekdayText(string $date): string
    {
        return AgentText::date($date);
    }
}

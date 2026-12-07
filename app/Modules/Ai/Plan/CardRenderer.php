<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use Carbon\CarbonImmutable;

/**
 * Детермінована картка плану (арх. 8.5.1 крок 7, 8.5.4; задача 1.5.6) — DTO card_schema 1 зі структурованих пунктів:
 * текст LLM у неї не потрапляє, крім явно редагованого тексту розсилки. Застосунок малює її стандартними компонентами з
 * фіксованого набору блоків (Blocks), кожен блок має fallback_text, дата — завжди з днем тижня.
 *
 *   {card_schema: 1, kind: "plan", plan_id, version, status, origin, expires_at, title, notices: [warning…],
 *    items: [{seq, group, type, status, enabled, exec_status, blocks: […]}],
 *    actions: {confirm_enabled, confirm_label, reject_label}}
 *
 * notices (задача 1.5.8) — блоки warning над пунктами: хід прочитав текст від клієнтки, схожий на команду помічнику
 * (коментар чи ім'я з веб-форми, UntrustedText). Порожній список — нічого підозрілого.
 *
 * Після виконання та сама картка показує exec_status кожного пункту (картка результату) і ручні дії розсилки етапу 1.
 */
final readonly class CardRenderer
{
    public const int SCHEMA = 1;

    public function __construct(private ItemHandlers $handlers) {}

    /**
     * @return array<string, mixed>
     */
    public function render(ActionPlan $plan, CarbonImmutable $now, string $timezone): array
    {
        $status = $plan->effectiveStatus($now);
        $items = [];

        foreach ($plan->visibleItems() as $item) {
            $items[] = [
                'seq' => $item->seq,
                'group' => $item->groupKey,
                'type' => $item->type->value,
                'status' => $item->status->value,
                'enabled' => $item->enabled,
                'exec_status' => $item->execStatus->value,
                'blocks' => $this->handlers->for($item->type)->blocks($item),
            ];
        }

        $open = $status === PlanStatus::Proposed;

        return [
            'card_schema' => self::SCHEMA,
            'kind' => 'plan',
            'plan_id' => $plan->id,
            'version' => $plan->version,
            'status' => $status->value,
            'origin' => $plan->origin->value,
            'expires_at' => $plan->expiresAt?->setTimezone($timezone)->toIso8601String(),
            'title' => $this->title($plan),
            'notices' => self::notices($plan->notices),
            'items' => $items,
            'actions' => [
                'confirm_enabled' => $open && $plan->confirmable(),
                'confirm_label' => $this->confirmLabel($plan),
                'reject_label' => (string) __('agent.plan.reject'),
            ],
            'result' => $status->isExecuted() || $status === PlanStatus::Reverted ? $this->result($plan) : null,
        ];
    }

    /**
     * Попередження про підозрілий текст від клієнток, прочитаний ходом (задача 1.5.8): блоки warning з fallback_text і
     * source (client_comment, client_name) — звідки текст.
     *
     * @param  list<array{source: string, label: string, signals: list<string>}>  $notices
     * @return list<array<string, mixed>>
     */
    public static function notices(array $notices): array
    {
        return array_map(static fn (array $notice): array => [
            ...Blocks::warning((string) __('agent.untrusted.notice.'.$notice['source'], ['label' => $notice['label']])),
            'source' => $notice['source'],
        ], $notices);
    }

    /** Заголовок картки за складом плану (арх. 8.5.7). */
    public function title(ActionPlan $plan): string
    {
        $items = $plan->visibleItems();
        $types = array_map(static fn (PlanItem $i): PlanItemType => $i->type, $items);
        $handlers = $this->handlers;

        if ($plan->origin === PlanOrigin::Undo) {
            return (string) __('agent.plan.title.undo');
        }

        $schedule = array_values(array_filter($items, static fn (PlanItem $i): bool => in_array($i->type, [PlanItemType::SetScheduleOverride, PlanItemType::SetDayOff], true)));
        $cancels = array_values(array_filter($items, static fn (PlanItem $i): bool => $i->type === PlanItemType::CancelAppointment));
        $dates = array_values(array_unique(array_filter(array_map(static fn (PlanItem $i): string => (string) ($i->preview()['date'] ?? ''), $items))));
        sort($dates);

        return match (true) {
            $items === [] => (string) __('agent.plan.title.empty'),
            count($schedule) === count($items) && count($schedule) > 1 => (string) __('agent.plan.title.schedule', ['from' => AgentText::date($dates[0]), 'to' => AgentText::date($dates[count($dates) - 1])]),
            in_array(PlanItemType::SetDayOff, $types, true) && $cancels !== [] && count($dates) === 1 => (string) trans_choice('agent.plan.title.day_off_cancel', count($cancels), ['date' => AgentText::date($dates[0], true)]),
            count($items) === 2 && $cancels !== [] && in_array(PlanItemType::CreateAppointment, $types, true) && $items[0]->groupKey === $items[1]->groupKey => (string) __('agent.plan.title.replace', [
                'when' => AgentText::date((string) ($cancels[0]->preview()['date'] ?? $dates[0])).', '.($cancels[0]->preview()['start'] ?? ''),
            ]),
            count($items) === 1 && $items[0]->type === PlanItemType::CreateAppointment => (string) __('agent.plan.title.book', [
                'when' => AgentText::date((string) ($items[0]->preview()['date'] ?? $dates[0] ?? '')).', '.($items[0]->preview()['start'] ?? ''),
            ]),
            count($items) === 1 => mb_strtoupper(mb_substr($handlers->for($items[0]->type)->summary($items[0]), 0, 1)).mb_substr($handlers->for($items[0]->type)->summary($items[0]), 1),
            default => (string) trans_choice('agent.plan.title.many', count($items)),
        };
    }

    /**
     * Короткий перелік пунктів для моделі й історії сесії: [{seq, type, status, enabled, summary}].
     *
     * @return list<array<string, mixed>>
     */
    public function overview(ActionPlan $plan): array
    {
        return array_map(fn (PlanItem $item): array => array_filter([
            'seq' => $item->seq,
            'type' => $item->type->value,
            'status' => $item->status->value,
            'enabled' => $item->enabled,
            'summary_uk' => $this->handlers->for($item->type)->summary($item),
            'problem_uk' => $item->problem()['text'] ?? null,
            'warnings_uk' => array_column($item->warnings(), 'text') ?: null,
        ], static fn (mixed $value): bool => $value !== null), $plan->visibleItems());
    }

    private function confirmLabel(ActionPlan $plan): string
    {
        $active = $plan->activeItems();
        $types = array_map(static fn (PlanItem $i): PlanItemType => $i->type, $active);

        return match (true) {
            $plan->origin === PlanOrigin::Undo => (string) __('agent.plan.confirm.undo'),
            $active !== [] && array_filter($types, static fn (PlanItemType $t): bool => ! in_array($t, [PlanItemType::SetScheduleOverride, PlanItemType::SetDayOff], true)) === [] => (string) __('agent.plan.confirm.schedule'),
            in_array(PlanItemType::SetDayOff, $types, true) && in_array(PlanItemType::CancelAppointment, $types, true) => (string) __('agent.plan.confirm.cancel_close_day'),
            $types === [PlanItemType::CreateAppointment] => (string) __('agent.plan.confirm.book'),
            default => (string) trans_choice('agent.plan.confirm.many', count($active)),
        };
    }

    /**
     * Підсумок виконання: скільки пунктів виконано й не виконано.
     *
     * @return array<string, int>
     */
    private function result(ActionPlan $plan): array
    {
        $count = static fn (ItemExecStatus $status): int => count(array_filter($plan->items, static fn (PlanItem $i): bool => ! $i->removed && $i->execStatus === $status));

        return ['executed' => $count(ItemExecStatus::Executed), 'failed' => $count(ItemExecStatus::Failed), 'skipped' => $count(ItemExecStatus::Skipped)];
    }
}

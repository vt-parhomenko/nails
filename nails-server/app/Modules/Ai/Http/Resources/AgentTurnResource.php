<?php

namespace App\Modules\Ai\Http\Resources;

use App\Modules\Ai\Data\AgentTurn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Хід агента майстра (арх. 7.4, 8.5.1; задача 1.5.5): стан і результат — те саме, що приходить подіями turn.* (SSE не є
 * джерелом істини: після перепідключення застосунок дочитує хід тут). Сум і витрат не віддаємо (майстер бачить лише
 * відсотки кредитів, арх. 8.9).
 *
 * @property-read AgentTurn $resource
 */
final class AgentTurnResource extends JsonResource
{
    public function __construct(private readonly AgentTurn $turn)
    {
        parent::__construct($turn);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $turn = $this->turn;

        return [
            'id' => $turn->id,
            /** Ідентифікатор команди на пристрої з POST /agent/turns. */
            'client_turn_id' => $turn->clientTurnId,
            /** queued → transcribing (лише аудіо) → running → completed | failed; cancelled — скасовано майстром чи новою командою. */
            'status' => $turn->status->value,
            'input' => $turn->input->value,
            /** Розпізнаний або набраний текст команди (null — ще розпізнається). */
            'transcript' => $turn->transcript,
            /** Коротка відповідь агента (turn.message), 1–2 речення. */
            'message' => $turn->responseText,
            /**
             * Інформаційна картка відповіді (turn.answer, card_schema 1): заголовок і блоки lines, slot_chips, warning, у
             * кожного fallback_text (невідомий блок застосунок показує цим текстом). null — картки немає.
             */
            'answer' => $turn->answer === null ? null : $this->answer($turn->answer),
            /** План дій для підтвердження (turn.plan): картка — GET /agent/plans/{plan_id}. null — хід плану не дав. */
            'plan_id' => $turn->planId,
            /** Уточнювальне питання агента (turn.clarification): відповідь — нова команда, варіанти — готові відповіді. */
            'clarification' => $turn->clarification === null ? null : [
                'question' => (string) ($turn->clarification['question'] ?? ''),
                'options' => array_values(array_map('strval', (array) ($turn->clarification['options'] ?? []))),
            ],
            /** Чому хід не дав результату: код (stt_failed, turn_budget_exceeded, turn_timeout, …) і текст для майстра. */
            'error' => $turn->error === null ? null : [
                'code' => $turn->error->value,
                'message' => (string) __('agent.failed.'.$turn->error->value),
            ],
            'created_at' => $turn->createdAt->toIso8601String(),
            'finished_at' => $turn->finishedAt?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private function answer(array $card): array
    {
        $string = static fn (mixed $value): ?string => is_string($value) ? $value : null;
        $strings = static fn (mixed $value): ?array => is_array($value) ? array_values(array_map('strval', $value)) : null;

        return [
            'card_schema' => (int) ($card['card_schema'] ?? 1),
            /** answer — інформаційна картка без підтвердження. */
            'kind' => (string) ($card['kind'] ?? 'answer'),
            'title' => $string($card['title'] ?? null),
            'blocks' => collect(is_array($card['blocks'] ?? null) ? $card['blocks'] : [])->map(fn (mixed $block): array => [
                /** lines, slot_chips, warning (набір арх. 8.5.4; новий тип — показати fallback_text). */
                'type' => (string) (is_array($block) ? ($block['type'] ?? 'lines') : 'lines'),
                'fallback_text' => (string) (is_array($block) ? ($block['fallback_text'] ?? '') : ''),
                /** warning: текст попередження. */
                'text' => is_array($block) ? $string($block['text'] ?? null) : null,
                /** lines: рядки. */
                'lines' => is_array($block) ? $strings($block['lines'] ?? null) : null,
                /** slot_chips: підпис (послуга й тривалість). */
                'label' => is_array($block) ? $string($block['label'] ?? null) : null,
                /** slot_chips: дата Y-m-d (null — чипи різних дат). */
                'date' => is_array($block) ? $string($block['date'] ?? null) : null,
                /** slot_chips: послуга й додаткові для швидкого запису на обраний чип (null — лише тривалість). */
                'service_id' => is_array($block) ? $string($block['service_id'] ?? null) : null,
                'addon_ids' => is_array($block) ? $strings($block['addon_ids'] ?? null) : null,
                /** slot_chips: вільні слоти; recommended — їх бачать і клієнти (★). */
                'slots' => is_array($block) && is_array($block['slots'] ?? null) ? collect($block['slots'])->map(fn (mixed $slot): array => [
                    'time' => (string) (is_array($slot) ? ($slot['time'] ?? '') : ''),
                    'start' => (string) (is_array($slot) ? ($slot['start'] ?? '') : ''),
                    'recommended' => is_array($slot) && ($slot['recommended'] ?? false) === true,
                    'staff_id' => (string) (is_array($slot) ? ($slot['staff_id'] ?? '') : ''),
                ])->values()->all() : null,
            ])->values()->all(),
        ];
    }
}

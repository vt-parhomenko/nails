<?php

namespace App\Modules\Ai\Http\Resources;

use App\Modules\Ai\Data\ActionLogEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Рядок журналу дій (GET /action-log, арх. 7.4, 8.5.6; задача 1.6.6). Тексти — українською для майстра; ПД — лише
 * коротке ім'я видимої клієнтки в `details`, без телефонів, нотаток і стану до й після зміни.
 *
 * @property-read ActionLogEntry $resource
 */
final class ActionLogEntryResource extends JsonResource
{
    public function __construct(private readonly ActionLogEntry $entry)
    {
        parent::__construct($entry);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $entry = $this->entry;
        $plan = $entry->plan;

        return [
            'id' => $entry->id,
            /**
             * Коли, у поясі тенанта.
             *
             * @format date-time
             */
            'occurred_at' => $entry->occurredAt->toIso8601String(),
            /** Хто зробив. */
            'actor' => [
                /**
                 * staff — майстер вручну; master_agent — помічник майстра (план, підтверджений майстром); client_agent —
                 * помічник у чаті з клієнткою (етап 2); client_web — клієнтка на сторінці запису чи за посиланням;
                 * client_tg_app — клієнтка в Telegram; system — автоматично; ops — служба підтримки.
                 */
                'type' => $entry->actor->value,
                /** Для показу: «Ви», «Помічник», «Помічник · Марія», ім'я майстра, «Клієнтка на сторінці запису», «Автоматично»… */
                'label' => $entry->actorLabel,
                /** Зробив помічник (агент), а не людина. */
                'is_assistant' => $entry->isAssistant,
                /** Зробив той, хто дивиться (сам чи його помічник). */
                'is_me' => $entry->isMe,
                /** Майстер, що діяв (сам чи через помічника); для клієнток, системи й служби підтримки — `null`. */
                'staff_id' => $entry->actorStaffId,
            ],
            /** Машинна назва дії: `appointment.cancel`, `schedule_exception.create`, `client.create`… */
            'operation' => $entry->operation,
            /** Що змінено: `appointment`, `client`, `schedule_exception`, `staff`, `service`, `booking_rules`, `tenant`, `landing`, `portfolio_item`, `channel_identity`, `conversation`. */
            'entity' => [
                'type' => $entry->entityType,
                'id' => $entry->entityId,
            ],
            /** Що зроблено: «Запис скасовано», «Вихідний», «Нова клієнтка»… */
            'title' => $entry->title,
            /** Подробиці: «Ірина С., пн, 7 грудня, 12:00», «пн, 7 грудня · Марія»; `null` — без подробиць. */
            'details' => $entry->details,
            /** Відкат плану (`plan.undo`) поверне саме цю зміну; `false` — зміна незворотна чи рядок не з плану. */
            'reversible' => $entry->reversible,
            /**
             * План помічника, до якого належить рядок; `null` — ручна зміна, клієнтка чи система: відкату з журналу немає.
             * Рядки одного плану йдуть поспіль; кнопку «Відкотити» показуйте один раз на план, коли `plan.undo.available`.
             */
            'plan' => $plan === null ? null : [
                'id' => $plan->id,
                /** Заголовок картки плану («Заміна запису: пн, 7 грудня, 12:00»); `null` — стерто разом з даними клієнтки. */
                'title' => $plan->title,
                /** master_agent — з команди майстра; undo — відкат іншого плану. */
                'origin' => $plan->origin->value,
                /** executed, partially_executed, reverted — відкочено. */
                'status' => $plan->status->value,
                /** План, який цей відкочує. */
                'undoes_plan_id' => $plan->undoesPlanId,
                /** План відкату, що відкотив цей. */
                'reverted_by_plan_id' => $plan->revertedByPlanId,
                /** Чи можна відкотити план зараз з журналу (POST /agent/plans/{id}/undo) і чому ні. */
                'undo' => [
                    'available' => $plan->undoAvailable,
                    /**
                     * Чому ні: not_yours — команду давав інший користувач; not_last — це не останній план; expired — минуло
                     * понад 24 год; already_reverted — уже відкочено; undo_of_undo — це сам відкат; not_executed — план не
                     * виконувався; nothing — зворотних змін немає. `null` — можна.
                     */
                    'reason' => $plan->undoReason,
                    /** Те саме для майстра; `null` — можна. */
                    'message' => $plan->undoMessage,
                    /**
                     * До якого моменту можна відкотити (у поясі тенанта); `null` — не можна.
                     *
                     * @format date-time
                     */
                    'until' => $plan->undoUntil?->toIso8601String(),
                ],
            ],
        ];
    }
}

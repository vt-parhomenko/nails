<?php

namespace App\Modules\Ai\Data;

use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;

/**
 * Рядок журналу дій для застосунку майстра (GET /action-log, задача 1.6.6, арх. 8.5.6): хто, коли й що зроблено
 * людськими словами, чи це помічник і до якого плану належить. Без ПД понад потрібне: клієнтка — лише коротким
 * ім'ям («Олена П.») і лише видима учаснику, без телефонів, нотаток і коментарів; стан до й після (before/after) не
 * віддається.
 */
final readonly class ActionLogEntry
{
    public function __construct(
        public string $id,
        /** У поясі тенанта. */
        public CarbonImmutable $occurredAt,
        public ActorKind $actor,
        /** «Ви», «Помічник», ім'я майстра, «Клієнтка на сторінці запису», «Автоматично»… */
        public string $actorLabel,
        public bool $isAssistant,
        /** Дію виконав цей користувач (сам чи його помічник). */
        public bool $isMe,
        /** Майстер, що діяв (сам чи через помічника); для клієнток, системи й підтримки — null. */
        public ?string $actorStaffId,
        public string $operation,
        public string $entityType,
        public string $entityId,
        public string $title,
        public ?string $details,
        /** Відкат плану поверне цю зміну. */
        public bool $reversible,
        public ?ActionLogPlan $plan,
    ) {}
}

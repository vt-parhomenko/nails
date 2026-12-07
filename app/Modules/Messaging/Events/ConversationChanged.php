<?php

namespace App\Modules\Messaging\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Розмова змінилася (задача 2.1.3): нове повідомлення клієнтки чи майстра, статус доставки, режим AI, прочитано. Після
 * коміту — realtime conversation.message {conversation_id} у топіки майстрів, що бачать розмову ($staffIds, арх. 5.6, 7.7).
 */
final readonly class ConversationChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $staffIds
     */
    public function __construct(
        public string $tenantId,
        public string $conversationId,
        public array $staffIds,
    ) {}
}

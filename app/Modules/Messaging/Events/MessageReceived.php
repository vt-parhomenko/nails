<?php

namespace App\Modules\Messaging\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Нове вхідне повідомлення клієнта в розмові (арх. 3.2, 13.1; задача 2.1.1) — після коміту конвеєра. Слухачі: скринька
 * (2.1.3, Listeners\RouteReceivedMessage — хто відповідає, inbox.attention, realtime conversation.message); далі —
 * охоронець (2.6) і клієнтський агент (2.5). Несе лише id.
 */
final readonly class MessageReceived implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $conversationId,
        public string $messageId,
        public string $channelIdentityId,
        public ?string $clientId,
    ) {}
}

<?php

namespace App\Modules\Messaging\Listeners;

use App\Modules\Messaging\Events\ConversationChanged;
use App\Platform\Realtime\PublishRealtimeUpdate;
use App\Platform\Realtime\RealtimeTopics;
use App\Platform\Realtime\RealtimeUpdate;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Розмова змінилася → conversation.message {conversation_id} у топіки майстрів, що її бачать (арх. 7.7): одна публікація
 * (канонічний топік + альтернативні), власниця отримує її через шаблон усіх майстрів. Застосунок перечитує скриньку й
 * відкриту розмову; тексту листування в події немає. Слухач синхронний і лише ставить публікацію в чергу.
 */
final readonly class PublishConversationChanged
{
    public const string TYPE = 'conversation.message';

    public function __construct(private Dispatcher $bus, private RealtimeTopics $topics) {}

    public function handle(ConversationChanged $event): void
    {
        if ($event->staffIds === []) {
            return;
        }

        $this->bus->dispatch(new PublishRealtimeUpdate(new RealtimeUpdate(
            array_map(fn (string $staffId): string => $this->topics->staff($event->tenantId, $staffId), $event->staffIds),
            self::TYPE,
            ['conversation_id' => $event->conversationId],
        )));
    }
}

<?php

namespace App\Modules\Messaging\Listeners;

use App\Modules\Messaging\Events\MessageReceived;
use App\Modules\Messaging\Jobs\RouteInboundMessage;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Нове повідомлення клієнтки → маршрутизація в скриньці (арх. 13.1, крок 5; задача 2.1.3): слухач синхронний і лише
 * ставить задачу RouteInboundMessage (черга notifications) — хто відповідає, inbox.attention, realtime.
 */
final readonly class RouteReceivedMessage
{
    public function __construct(private Dispatcher $bus) {}

    public function handle(MessageReceived $event): void
    {
        $this->bus->dispatch(new RouteInboundMessage($event->tenantId, $event->conversationId, $event->messageId));
    }
}

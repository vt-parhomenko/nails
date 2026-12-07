<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\Notifications\Events\StaffNotificationCreated;
use App\Platform\Realtime\PublishRealtimeUpdate;
use App\Platform\Realtime\RealtimeTopics;
use App\Platform\Realtime\RealtimeUpdate;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Нове сповіщення в стрічці → notification.created {notification_id, type} у топік користувача (арх. 7.7). Слухач
 * синхронний і лише ставить публікацію в чергу; тексту сповіщення (ім'я клієнтки) у події немає — застосунок
 * перечитує стрічку.
 */
final readonly class PublishNotificationCreated
{
    public const string TYPE = 'notification.created';

    public function __construct(private Dispatcher $bus, private RealtimeTopics $topics) {}

    public function handle(StaffNotificationCreated $event): void
    {
        $this->bus->dispatch(new PublishRealtimeUpdate(new RealtimeUpdate(
            [$this->topics->user($event->tenantId, $event->userId)],
            self::TYPE,
            ['notification_id' => $event->notificationId, 'type' => $event->type->value],
        )));
    }
}

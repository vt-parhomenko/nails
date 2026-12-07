<?php

namespace App\Modules\Ai\Listeners;

use App\Modules\Ai\Events\ActionPlanChanged;
use App\Platform\Realtime\PublishRealtimeUpdate;
use App\Platform\Realtime\RealtimeTopics;
use App\Platform\Realtime\RealtimeUpdate;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * План змінився → plan.updated {plan_id, card} чи plan.executed {plan_id, card} у топік користувача (арх. 7.7): слухач
 * синхронний і лише ставить публікацію в чергу (PublishRealtimeUpdate), тож збій хаба не впливає на відповідь API.
 */
final readonly class PublishPlanChanged
{
    public function __construct(private Dispatcher $bus, private RealtimeTopics $topics) {}

    public function handle(ActionPlanChanged $event): void
    {
        $this->bus->dispatch(new PublishRealtimeUpdate(new RealtimeUpdate(
            [$this->topics->user($event->tenantId, $event->userId)],
            $event->type,
            ['plan_id' => $event->planId, 'card' => $event->card],
        )));
    }
}

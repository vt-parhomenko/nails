<?php

namespace App\Modules\Ai\Agent;

use App\Platform\Realtime\RealtimePublisher;
use App\Platform\Realtime\RealtimeTopics;
use App\Platform\Realtime\RealtimeUpdate;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Події ходу агента в застосунок (арх. 7.7, 8.5.1; задача 1.5.5): turn.accepted, turn.transcript, turn.status,
 * turn.message, turn.answer, turn.completed, turn.failed — у топік користувача …/rt/t/{tenant}/u/{user}, який уже
 * дозволяє токен підписника. Кожна подія має turn_id: застосунок відкидає події старого ходу.
 *
 * Публікує сама задача ходу (RunMasterTurn) прямо через RealtimePublisher, а не задачею PublishRealtimeUpdate в черзі
 * notifications: кілька процесів тієї черги могли б переставити turn.status і turn.answer місцями, а хід і так
 * виконується у воркері (арх. 7.7: «або RealtimePublisher::publish() прямо з задачі ходу»). Збій хаба хід не ламає:
 * SSE не є джерелом істини, після перепідключення застосунок дочитує GET /agent/turns/{id}; збій лише в журнал.
 */
final readonly class TurnEvents
{
    public function __construct(
        private RealtimePublisher $publisher,
        private RealtimeTopics $topics,
        private LoggerInterface $log,
        private string $tenantId,
        private string $userId,
        private string $turnId,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function publish(string $type, array $data = []): void
    {
        try {
            $this->publisher->publish(new RealtimeUpdate(
                [$this->topics->user($this->tenantId, $this->userId)],
                $type,
                ['turn_id' => $this->turnId] + $data,
            ));
        } catch (Throwable $e) {
            $this->log->warning('Agent turn event was not published.', ['type' => $type, 'turn_id' => $this->turnId, 'error' => $e::class]);
        }
    }

    public function status(string $text): void
    {
        $this->publish('turn.status', ['text' => $text]);
    }
}

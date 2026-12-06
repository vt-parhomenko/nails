<?php

namespace Tests\Support\Realtime;

use App\Platform\Realtime\RealtimePublisher;
use App\Platform\Realtime\RealtimeUpdate;

/**
 * Публікатор для тестів: запам'ятовує оновлення замість HTTP POST у хаб. QUEUE_CONNECTION=sync, тож задача
 * PublishRealtimeUpdate виконується одразу після коміту зміни.
 */
final class RecordingRealtimePublisher implements RealtimePublisher
{
    /** @var list<RealtimeUpdate> */
    public array $published = [];

    public static function bind(): self
    {
        $publisher = new self;
        app()->instance(RealtimePublisher::class, $publisher);

        return $publisher;
    }

    public function publish(RealtimeUpdate $update): void
    {
        $this->published[] = $update;
    }

    /**
     * @return list<array{topics: list<string>, type: string, data: array<string, mixed>}>
     */
    public function summary(): array
    {
        return array_map(static fn (RealtimeUpdate $update): array => [
            'topics' => $update->topics,
            'type' => $update->type,
            'data' => $update->data,
        ], $this->published);
    }
}

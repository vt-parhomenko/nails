<?php

namespace App\Platform\Realtime;

use App\Platform\Tenancy\Jobs\SystemJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Публікація події realtime (арх. 7.7) — задача Horizon у черзі notifications (supervisor fast, власний пул). Даних
 * тенанта не читає: отримує готові топіки й дані, тож #[SystemJob]. Подія застаріває за секунди, а SSE не є джерелом
 * істини, тож повторів мало й вони короткі.
 */
#[SystemJob]
final class PublishRealtimeUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [1, 5];

    public function __construct(public readonly RealtimeUpdate $update)
    {
        $this->onQueue('notifications');
    }

    public function handle(RealtimePublisher $publisher): void
    {
        $publisher->publish($this->update);
    }
}

<?php

namespace App\Platform\EdgeCache;

use App\Platform\Tenancy\Jobs\SystemJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Purge HTML публічних сторінок (арх. 11.3) — задача Horizon у черзі default (supervisor fast: 5 спроб із
 * backoff, арх. 9.4). Даних тенанта не читає: отримує готові URL, тож #[SystemJob].
 */
#[SystemJob]
final class PurgeEdgeCache implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $urls
     */
    public function __construct(public readonly array $urls)
    {
        $this->onQueue('default');
    }

    public function handle(EdgeCache $cache): void
    {
        $cache->purge($this->urls);
    }
}

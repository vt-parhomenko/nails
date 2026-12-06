<?php

namespace App\Platform\EdgeCache;

use Psr\Log\LoggerInterface;

/**
 * Без Cloudflare (dev, CI, сервер до налаштування зони — CLOUDFLARE_ZONE_ID і CLOUDFLARE_API_TOKEN порожні): purge
 * лише пишеться в журнал. Поки Cache Rules немає (1.3.4), edge HTML і не кешує.
 */
final readonly class NullEdgeCache implements EdgeCache
{
    public function __construct(private LoggerInterface $logger) {}

    public function purge(array $urls): void
    {
        $this->logger->debug('Edge cache purge skipped: Cloudflare is not configured.', ['urls' => count($urls)]);
    }
}

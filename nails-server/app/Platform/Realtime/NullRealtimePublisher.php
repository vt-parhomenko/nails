<?php

namespace App\Platform\Realtime;

use Psr\Log\LoggerInterface;

/**
 * Без хаба (MERCURE_URL чи MERCURE_PUBLISHER_JWT_KEY порожні — тести, CI): публікація лише пишеться в журнал.
 */
final readonly class NullRealtimePublisher implements RealtimePublisher
{
    public function __construct(private LoggerInterface $logger) {}

    public function publish(RealtimeUpdate $update): void
    {
        $this->logger->debug('Realtime publish skipped: Mercure is not configured.', [
            'type' => $update->type,
            'topics' => count($update->topics),
        ]);
    }
}

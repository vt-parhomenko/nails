<?php

namespace App\Modules\Ai\Data;

/**
 * Аудіо голосової команди для збереження (StoreVoiceInput, арх. 8.3, 8.5.1 крок 3): байти з запиту застосунку, MIME,
 * тривалість, яку назвав застосунок (null — лише з файлу), хід агента (1.5.5) чи голосове повідомлення клієнта (етап 2).
 */
final readonly class NewVoiceInput
{
    public function __construct(
        public string $tenantId,
        public string $audio,
        public string $mimeType,
        public ?int $clientDurationMs = null,
        public ?string $turnId = null,
        public ?string $messageId = null,
    ) {}
}

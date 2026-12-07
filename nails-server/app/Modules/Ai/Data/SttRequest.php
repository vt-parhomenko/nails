<?php

namespace App\Modules\Ai\Data;

use InvalidArgumentException;

/**
 * Розпізнавання голосової команди (арх. 8.3): аудіо M4A (AAC, 16 кГц, моно) до 60 с і 2 MB, тривалість — для оцінки
 * вартості до виклику, keyterms — словник тенанта (VocabularyBuilder з 1.5.3).
 */
final readonly class SttRequest
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    /**
     * @param  list<string>  $keyterms
     */
    public function __construct(
        public string $tenantId,
        public string $audio,
        public string $mimeType,
        public int $durationMs,
        public array $keyterms = [],
        public ?string $turnId = null,
    ) {
        if ($audio === '' || strlen($audio) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Audio must be between 1 byte and 2 MB.');
        }

        if ($durationMs <= 0 || $durationMs > 60_000) {
            throw new InvalidArgumentException('Audio duration must be between 1 ms and 60 s.');
        }
    }
}

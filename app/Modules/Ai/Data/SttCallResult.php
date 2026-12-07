<?php

namespace App\Modules\Ai\Data;

/**
 * Відповідь одного запиту розпізнавання (SttTranscriber) так, як її віддав OpenRouter: текст, слова з часом
 * (verbose_json), мова, id генерації (X-Generation-Id; null — заголовка не було), собівартість з usage.cost (null — її
 * не було) і usage.seconds, скільки keyterms надіслано, затримка запиту.
 */
final readonly class SttCallResult
{
    /**
     * @param  list<array{word: string, start: float, end: float, confidence: float|null}>  $words
     */
    public function __construct(
        public string $text,
        public array $words,
        public ?string $language,
        public ?string $generationId,
        public ?int $costMicros,
        public ?string $audioSeconds,
        public int $keytermsSent,
        public bool $verbose,
        public int $latencyMs,
    ) {}
}

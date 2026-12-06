<?php

namespace App\Modules\Ai\Data;

/**
 * Розпізнаний текст (арх. 8.3): модель, що відповіла (і чи це запасна), слова з часом (verbose_json), id генерації
 * (X-Generation-Id), собівартість і спроби попередніх моделей (для voice_inputs і журналу, 1.5.3).
 */
final readonly class Transcript
{
    /**
     * @param  list<array{word: string, start: float, end: float, confidence: float|null}>  $words
     * @param  list<array{model: string, error: string}>  $failedAttempts
     */
    public function __construct(
        public string $text,
        public array $words,
        public ?string $language,
        public string $model,
        public string $generationId,
        public bool $fallbackUsed,
        public int $costMicros,
        public ?string $audioSeconds,
        public int $latencyMs,
        public ?string $usageEventId,
        public array $failedAttempts,
    ) {}

    public function withUsageEvent(?string $usageEventId): self
    {
        return new self(
            $this->text, $this->words, $this->language, $this->model, $this->generationId, $this->fallbackUsed,
            $this->costMicros, $this->audioSeconds, $this->latencyMs, $usageEventId, $this->failedAttempts,
        );
    }
}

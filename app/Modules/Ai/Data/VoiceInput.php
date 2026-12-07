<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Enums\VoiceInputStatus;
use App\Modules\Ai\Enums\VoiceSttMode;
use Carbon\CarbonImmutable;

/**
 * Голосовий вхід (voice_inputs, арх. 4.8): де аудіо (audio_path на диску voice; null — видалено за строком чи режим
 * device), що розпізнано й до коли зберігається аудіо.
 *
 * @phpstan-type Word array{word: string, start: float, end: float, confidence: float|null}
 * @phpstan-type Span array{from: int, to: int, text: string, start: float, end: float, confidence: float}
 */
final readonly class VoiceInput
{
    /**
     * @param  list<Word>  $words
     * @param  list<Span>  $lowConfidenceSpans
     * @param  list<array{model: string, error: string}>  $attempts
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $turnId,
        public VoiceSttMode $sttMode,
        public VoiceInputStatus $status,
        public ?string $audioPath,
        public ?int $durationMs,
        public ?string $mimeType,
        public ?string $sttModel,
        public bool $fallbackUsed,
        public ?string $text,
        public array $words,
        public array $lowConfidenceSpans,
        public array $attempts,
        public ?string $errorCode,
        public ?string $usageEventId,
        public bool $keepForDataset,
        public CarbonImmutable $retentionUntil,
    ) {}
}

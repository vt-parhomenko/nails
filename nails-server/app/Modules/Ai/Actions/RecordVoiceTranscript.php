<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Data\Transcript;
use App\Modules\Ai\Enums\VoiceInputStatus;
use App\Modules\Ai\Support\LowConfidenceSpans;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Результат розпізнавання сервером (SttGateway) у voice_inputs (арх. 4.8, 8.10 «що логувати: STT»): модель, чи
 * спрацювала запасна, мова, текст, слова з часом і впевненістю, ділянки з низькою впевненістю, невдалі спроби інших
 * моделей, затримка й факт витрати (usage_events). status = transcribed.
 */
final class RecordVoiceTranscript
{
    public function handle(Connection $db, string $voiceInputId, Transcript $transcript, CarbonImmutable $now): void
    {
        $db->table('voice_inputs')->where('id', $voiceInputId)->update([
            'status' => VoiceInputStatus::Transcribed->value,
            'stt_model' => $transcript->model,
            'fallback_used' => $transcript->fallbackUsed,
            'language' => $transcript->language === null ? null : mb_substr($transcript->language, 0, 40),
            'text' => mb_substr($transcript->text, 0, 5000),
            'words' => json_encode($transcript->words, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'low_confidence_spans' => json_encode(LowConfidenceSpans::of($transcript->words), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'stt_attempts' => json_encode($transcript->failedAttempts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'error_code' => null,
            'latency_ms' => $transcript->latencyMs,
            'usage_event_id' => $transcript->usageEventId,
            'updated_at' => $now->utc()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}

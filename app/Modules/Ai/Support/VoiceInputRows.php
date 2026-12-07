<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Data\VoiceInput;
use App\Modules\Ai\Enums\VoiceInputStatus;
use App\Modules\Ai\Enums\VoiceSttMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Читання voice_inputs у транзакції тенанта (RLS): рядок → VoiceInput.
 */
final class VoiceInputRows
{
    public static function find(Connection $db, string $voiceInputId): ?VoiceInput
    {
        $row = $db->table('voice_inputs')->where('id', $voiceInputId)->first();

        return $row instanceof stdClass ? self::view($row) : null;
    }

    private static function view(stdClass $row): VoiceInput
    {
        return new VoiceInput(
            id: (string) $row->id,
            tenantId: (string) $row->tenant_id,
            turnId: $row->turn_id === null ? null : (string) $row->turn_id,
            sttMode: VoiceSttMode::from((string) $row->stt_mode),
            status: VoiceInputStatus::from((string) $row->status),
            audioPath: $row->audio_path === null ? null : (string) $row->audio_path,
            durationMs: $row->duration_ms === null ? null : (int) $row->duration_ms,
            mimeType: $row->mime === null ? null : (string) $row->mime,
            sttModel: $row->stt_model === null ? null : (string) $row->stt_model,
            fallbackUsed: (bool) $row->fallback_used,
            text: $row->text === null ? null : (string) $row->text,
            words: self::list($row->words),
            lowConfidenceSpans: self::list($row->low_confidence_spans),
            attempts: self::list($row->stt_attempts),
            errorCode: $row->error_code === null ? null : (string) $row->error_code,
            usageEventId: $row->usage_event_id === null ? null : (string) $row->usage_event_id,
            keepForDataset: (bool) $row->keep_for_dataset,
            retentionUntil: CarbonImmutable::parse((string) $row->retention_until),
        );
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }
}

<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Data\NewVoiceInput;
use App\Modules\Ai\Data\SttRequest;
use App\Modules\Ai\Data\VoiceInput;
use App\Modules\Ai\Enums\VoiceInputStatus;
use App\Modules\Ai\Enums\VoiceSttMode;
use App\Modules\Ai\Exceptions\VoiceInputRejected;
use App\Modules\Ai\Support\AudioDuration;
use App\Modules\Ai\Support\VoiceAudio;
use App\Modules\Ai\Support\VoiceInputRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

/**
 * Зберегти аудіо голосової команди (арх. 8.3, 8.5.1 крок 3; задача 1.5.3) у транзакції тенанта: файл — на приватний
 * диск voice, рядок voice_inputs зі status = stored і retention_until = зараз + ai_settings.audio_retention_days
 * (типово ai.voice.audio_retention_days, 30 днів, арх. 9.6). Відкат транзакції видаляє файл.
 *
 * Перевірки (VoiceInputRejected): не порожнє, ≤ 2 MB, формат з ai.voice.mime_types, тривалість ≤ 60 с. Тривалість —
 * із самого файлу (AudioDuration: M4A, WAV), бо від неї залежить оцінка вартості до виклику; якщо формат її не дає —
 * з запиту застосунку, інакше оцінка за розміром (AAC 32 кбіт/с ≈ 4000 Б/с, тобто згори). Кодеки дописують кілька
 * десятків мілісекунд, тож до 61 с приймається й записується як 60 с.
 */
final readonly class StoreVoiceInput
{
    /** Скільки понад 60 с ще вважаємо «60 с» (доповнення кодека). */
    private const int DURATION_TOLERANCE_MS = 1_000;

    public function __construct(private VoiceAudio $audio) {}

    public function handle(Connection $db, NewVoiceInput $input, CarbonImmutable $now): VoiceInput
    {
        $bytes = strlen($input->audio);
        $mime = VoiceAudio::baseMime($input->mimeType);

        if ($bytes === 0) {
            throw new VoiceInputRejected(VoiceInputRejected::EMPTY, 'The audio is empty.');
        }

        if ($bytes > SttRequest::MAX_BYTES) {
            throw new VoiceInputRejected(VoiceInputRejected::TOO_LARGE, 'The audio is larger than 2 MB.');
        }

        if (! in_array($mime, array_map('strval', (array) config('ai.voice.mime_types', [])), true)) {
            throw new VoiceInputRejected(VoiceInputRejected::UNSUPPORTED_TYPE, "Audio type {$mime} is not supported.");
        }

        $duration = AudioDuration::milliseconds($input->audio, $mime) ?? $input->clientDurationMs ?? intdiv($bytes * 1000, 4000);

        if ($duration > 60_000 + self::DURATION_TOLERANCE_MS) {
            throw new VoiceInputRejected(VoiceInputRejected::TOO_LONG, 'The audio is longer than 60 seconds.');
        }

        $duration = max(1, min(60_000, $duration));
        $id = (string) Str::uuid7();
        $path = VoiceAudio::path($input->tenantId, $id, $now->utc()->format('Y-m'), $mime);
        $days = $db->table('ai_settings')->where('tenant_id', $input->tenantId)->value('audio_retention_days');
        $retention = $now->addDays(is_numeric($days) ? (int) $days : max(1, config()->integer('ai.voice.audio_retention_days', 30)));

        $this->audio->put($path, $input->audio);
        $db->afterRollBack(fn () => $this->audio->delete($path));

        $db->table('voice_inputs')->insert([
            'id' => $id,
            'tenant_id' => $input->tenantId,
            'turn_id' => $input->turnId,
            'message_id' => $input->messageId,
            'stt_mode' => VoiceSttMode::Server->value,
            'status' => VoiceInputStatus::Stored->value,
            'audio_path' => $path,
            'audio_bytes' => $bytes,
            'duration_ms' => $duration,
            'mime' => $mime,
            'retention_until' => $retention->utc()->format('Y-m-d H:i:s.uP'),
            'created_at' => $now->utc()->format('Y-m-d H:i:s.uP'),
            'updated_at' => $now->utc()->format('Y-m-d H:i:s.uP'),
        ]);

        return VoiceInputRows::find($db, $id) ?? throw new LogicException('The stored voice input is not visible.');
    }
}

<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Data\VoiceInput;
use App\Modules\Ai\Enums\VoiceInputStatus;
use App\Modules\Ai\Enums\VoiceSttMode;
use App\Modules\Ai\Support\VoiceInputRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Текст, розпізнаний вбудованим розпізнаванням Android (input = voice_device, арх. 8.3; задача 1.5.3): рядок
 * voice_inputs зі stt_mode = device і status = transcribed без аудіо (його на сервер не надсилають), тож retention_until —
 * зараз. Так датасет виправлень і журнал ходу бачать і цей режим.
 */
final class RecordDeviceTranscript
{
    public function handle(Connection $db, string $tenantId, string $text, ?string $turnId, CarbonImmutable $now): VoiceInput
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 5000) {
            throw new InvalidArgumentException('A device transcript must be 1–5000 characters long.');
        }

        $id = (string) Str::uuid7();
        $at = $now->utc()->format('Y-m-d H:i:s.uP');

        $db->table('voice_inputs')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'turn_id' => $turnId,
            'stt_mode' => VoiceSttMode::Device->value,
            'status' => VoiceInputStatus::Transcribed->value,
            'text' => $text,
            'retention_until' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        return VoiceInputRows::find($db, $id) ?? throw new LogicException('The stored voice input is not visible.');
    }
}

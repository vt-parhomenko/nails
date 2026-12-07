<?php

namespace App\Modules\Ai\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Позначити аудіо голосових входів тенанта видаленим (ai:prune-voice-audio, арх. 9.6): audio_path = null й
 * audio_deleted_at — лише для тих, у кого строк минув і немає позначки для датасету (позначку могли поставити між
 * вибором кандидатів і цим кроком). Самі файли команда видаляє раніше: шлях у БД ніколи не веде до вже стертого файлу
 * надовго, а повторний запуск після збою просто ще раз видалить відсутній файл.
 */
final class ForgetVoiceAudio
{
    /**
     * @param  list<string>  $voiceInputIds
     * @return int скільки рядків позначено
     */
    public function handle(Connection $db, array $voiceInputIds, CarbonImmutable $now): int
    {
        if ($voiceInputIds === []) {
            return 0;
        }

        $at = $now->utc()->format('Y-m-d H:i:s.uP');

        return $db->table('voice_inputs')
            ->whereIn('id', $voiceInputIds)
            ->whereNotNull('audio_path')
            ->where('keep_for_dataset', false)
            ->where('retention_until', '<=', $at)
            ->update(['audio_path' => null, 'audio_deleted_at' => $at, 'updated_at' => $at]);
    }
}

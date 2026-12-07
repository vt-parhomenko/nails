<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\VoiceInputStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Розпізнати голосову команду не вдалося (арх. 8.3, «Обидві моделі не відповіли»): status = failed, код (stt_failed —
 * жодна модель не дала тексту; credits_exhausted, ai_daily_limit — облік не дозволив виклик; unavailable — OpenRouter
 * не налаштовано чи недоступний) і спроби моделей. Аудіо лишається до retention_until: майстер може «Спробувати ще».
 */
final class RecordVoiceSttFailure
{
    public const string STT_FAILED = 'stt_failed';

    public const string CREDITS_EXHAUSTED = 'credits_exhausted';

    public const string AI_DAILY_LIMIT = 'ai_daily_limit';

    public const string UNAVAILABLE = 'unavailable';

    /**
     * @param  list<array{model: string, error: string}>  $attempts
     */
    public function handle(Connection $db, string $voiceInputId, string $errorCode, array $attempts, CarbonImmutable $now): void
    {
        if (! in_array($errorCode, [self::STT_FAILED, self::CREDITS_EXHAUSTED, self::AI_DAILY_LIMIT, self::UNAVAILABLE], true)) {
            throw new InvalidArgumentException("Unknown speech recognition error code {$errorCode}.");
        }

        $db->table('voice_inputs')->where('id', $voiceInputId)->update([
            'status' => VoiceInputStatus::Failed->value,
            'error_code' => $errorCode,
            'stt_attempts' => json_encode($attempts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_at' => $now->utc()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}

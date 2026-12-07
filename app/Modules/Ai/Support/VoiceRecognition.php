<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Actions\RecordVoiceSttFailure;
use App\Modules\Ai\Actions\RecordVoiceTranscript;
use App\Modules\Ai\Contracts\SttGateway;
use App\Modules\Ai\Data\SttRequest;
use App\Modules\Ai\Data\VoiceInput;
use App\Modules\Ai\Exceptions\AiUnavailable;
use App\Modules\Ai\Exceptions\SttFailed;
use App\Modules\Ai\Exceptions\VoiceInputRejected;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use App\Modules\Identity\Data\Member;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Розпізнати збережений голосовий вхід (арх. 8.3, 8.5.1 крок 5; задача 1.5.3) — те, що задача ходу агента майстра
 * (RunMasterTurn, 1.5.5) робить перед циклом агента:
 * 1. рядок voice_inputs і аудіо з приватного диска (коротка транзакція тенанта);
 * 2. словник учасника (VocabularyBuilder: власниця — усі клієнти, майстер студії — свої);
 * 3. SttGateway поза транзакцією (Scribe v2 → Nova-3, кожна спроба — CostMeter);
 * 4. результат чи відмова — у voice_inputs (коротка транзакція), виняток іде далі (turn.failed з кодом — 1.5.5).
 *
 * Викликати лише поза транзакцією БД (CostMeter::meter()).
 */
final readonly class VoiceRecognition
{
    public function __construct(
        private TenantDb $tenants,
        private VocabularyBuilder $vocabulary,
        private SttGateway $stt,
        private VoiceAudio $audio,
        private RecordVoiceTranscript $recordTranscript,
        private RecordVoiceSttFailure $recordFailure,
    ) {}

    /**
     * @throws VoiceInputRejected аудіо вже немає
     * @throws SttFailed жодна модель не дала тексту
     * @throws InsufficientCredits
     * @throws DailyAiLimitExceeded
     * @throws UsageCostUnknown
     * @throws AiUnavailable OpenRouter не налаштовано
     */
    public function transcribe(Member $member, string $voiceInputId): VoiceInput
    {
        $input = $this->tenants->run($member->tenantId, fn (Connection $db): ?VoiceInput => VoiceInputRows::find($db, $voiceInputId))
            ?? throw new LogicException("Voice input {$voiceInputId} is not visible to the tenant.");
        $bytes = $input->audioPath === null ? null : $this->audio->get($input->audioPath);

        if ($bytes === null || $input->mimeType === null || $input->durationMs === null) {
            throw new VoiceInputRejected(VoiceInputRejected::NO_AUDIO, 'The voice input has no audio to transcribe.');
        }

        $request = new SttRequest($member->tenantId, $bytes, $input->mimeType, $input->durationMs, $this->vocabulary->for($member), $input->turnId);

        try {
            $transcript = $this->stt->transcribe($request);
        } catch (SttFailed $e) {
            $this->fail($member, $voiceInputId, RecordVoiceSttFailure::STT_FAILED, $e->attempts);

            throw $e;
        } catch (InsufficientCredits $e) {
            $this->fail($member, $voiceInputId, RecordVoiceSttFailure::CREDITS_EXHAUSTED, []);

            throw $e;
        } catch (DailyAiLimitExceeded $e) {
            $this->fail($member, $voiceInputId, RecordVoiceSttFailure::AI_DAILY_LIMIT, []);

            throw $e;
        } catch (AiUnavailable|UsageCostUnknown $e) {
            $this->fail($member, $voiceInputId, RecordVoiceSttFailure::UNAVAILABLE, []);

            throw $e;
        }

        return $this->tenants->run($member->tenantId, function (Connection $db) use ($voiceInputId, $transcript): VoiceInput {
            $this->recordTranscript->handle($db, $voiceInputId, $transcript, CarbonImmutable::now());

            return VoiceInputRows::find($db, $voiceInputId) ?? throw new LogicException("Voice input {$voiceInputId} disappeared.");
        });
    }

    /**
     * @param  list<array{model: string, error: string}>  $attempts
     */
    private function fail(Member $member, string $voiceInputId, string $code, array $attempts): void
    {
        $this->tenants->run($member->tenantId, fn (Connection $db) => $this->recordFailure->handle($db, $voiceInputId, $code, $attempts, CarbonImmutable::now()));
    }
}
